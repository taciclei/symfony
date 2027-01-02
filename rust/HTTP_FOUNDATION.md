# HttpFoundation native slices

Rust handles the reads and writes that it can finish without calling PHP back: bags, headers, request and response getters, bodies, paths, formats, languages, matchers and cache directives. When it cannot, it returns the call to the original Symfony code.

Earlier versions also ran the remaining code in Rust, through PHP closures for each property, override or hook. Creating these closures cost more than the work itself, so the original code runs there again. The sections below named "boundary" describe that earlier design. Their Rust functions still exist, but Symfony no longer calls those that need closures. The sections on reads, writes and native methods are current.

OPcache compiles a call from a PHP method to another method of the same class as a call to PHP code. A child class must not replace such a method with a native one: `ParameterBag::getAlpha()`, `getAlnum()` and `getDigits()` read an `InputBag` through `get()` for this reason, since `InputBag::getString()` is native.

## Parameter bag construction

The [native constructor](src/http_foundation/parameter_bag.rs) shares the source array through Zend copy-on-write. Entries keep their references and object identities. Zend sees the property immediately and can collect cycles involving the bag. InputBag and ServerBag inherit the same constructor.

The [Zend bridge](src/zend_bridge.c) exposes the protected array property and the optional promoted parameter with its original name and empty default. It writes directly only to the uninitialized slot of a verified layout. On hooks, lazy objects, previously initialized or unset properties and changed layouts, Zend performs the assignment in the declaring scope. This preserves existing property references, invokes setters and releases old values in order. A type error occurs before any write.

Reflection reports the constructor as internal when the native trait is active. The [PHP trait](../src/Symfony/Component/HttpFoundation/Internal/ParameterBagConstructor.php) supplies the promoted constructor when the extension is absent or older, on debug builds, with OPcache preload and after dynamic loading.

The [13 additional cases](tests/ParameterBagConstructorTest.php) pass on the pinned sources, the PHP adapter and the extension. A separate local comparison exercised 16,384 combinations per configuration, including references, lazy ghosts and proxies, subclasses, hooked properties, repeated construction and invalid arguments. The outputs agreed across CLI, OPcache, tracing JIT and reused FPM workers with and without preload. The PHP 8.5.14 debug run passed 169 focused tests and 474 assertions per preload mode. A further 250 observations under both weak and strict typing agreed on reflection, type errors, reference writes, reentrant destructors and a suspended setter. The [CI check](integration/parameter-constructor.php) verifies the expected method origin, repeats the trait include and checks 4,096 iterations under tracing JIT in each mode.

### Parameter bag measurements

Eleven rounds ran the unchanged [creation benchmark](benchmarks/request-creation.php) in separate processes on PHP 8.5.6 with OPcache enabled on macOS arm64. Each process timed 14,000 calls per operation. Process order alternated between rounds. All three builds produced the same request snapshot. An earlier run overlapped the final Python checks. That run measured InputBag at 59.3 ns against 72.6 ns in PHP. All 18 InputBag and Request cases were faster than the preceding build in that run. The table uses an independent repeat after all checks completed. The table shows median nanoseconds per operation.

| Case | Pinned PHP | Extension at `690f70f4d4` | New extension | Rounds faster than previous |
| --- | ---: | ---: | ---: | ---: |
| `inputInitial` | 73.9 | 71.2 | 58.1 | 11/11 |
| `requestEmpty` | 1,073.2 | 963.4 | 867.9 | 10/11 |
| `requestServer` | 2,122.0 | 1,393.1 | 1,306.6 | 11/11 |
| `createRoot` | 2,734.4 | 2,029.4 | 1,956.3 | 11/11 |
| `createAbsolute` | 3,382.0 | 2,450.7 | 2,367.3 | 11/11 |
| `createPost` | 3,105.5 | 2,368.3 | 2,283.8 | 10/11 |
| `createPatch` | 2,738.7 | 2,076.5 | 1,995.8 | 11/11 |

The full creation group measured lower medians than pinned PHP in 28 of 28 cases. All 18 InputBag and Request cases also beat the previous extension. The first ten operations measure server header extraction, HeaderBag and FileBag separately. In the first run nine of the ten controls took longer than on the previous build. Eight controls still took longer in the repeat, including server header extraction at 222.9 ns against 215.6 ns and single header construction at 153.8 ns against 149.5 ns. All controls remain in the report.

The separate full component comparison used five rounds of 3,000 iterations and kept every control. HttpFoundation had 644 lower medians out of 647. The strict check exited with status 1. The cases without a gain were `readerTypes`, `limit reset 1`, `limit reset 4`.

## ParameterBag boundary

| Surface | Rust responsibility | Retained PHP or Zend boundary |
| --- | --- | --- |
| all, get, has, keys | Missing/null selection, array validation, key enumeration and string key conversion | Scoped property reads, coalescing access to uninitialized properties and exception formatting |
| getString, getAlpha, getAlnum, getDigits | Virtual lookup, scalar/Stringable validation and conversion selection | Zend string conversion and the original PCRE expressions |
| getInt, getBoolean, filterCallback | Virtual filter dispatch, null rejection and callback option construction | Existing PHP signatures, scalar return checks and exception classes/messages |
| filter and nested array traversal | Option normalization, flag policy, callback validation, invalid-result handling, iterative traversal and active-reference cycle detection | Zend filter_var, bitwise coercions, typed-reference assignment and exception formatting |
| getEnum | Uses native get through the existing virtual method | The original typed return inside try/catch, enum factory invocation and previous-exception chain |
| [Constructor](#parameter-bag-construction) | Shallow copy into a fresh promoted property | Zend metadata, type errors, property hooks, lazy objects and replacement writes |
| Writes, count, iterator | No additional policy to port in this slice | Direct typed property operations, array_replace, count and the anonymous ArrayIterator subclass |

Policy, validation decisions and traversal belong in Rust whenever PHP behavior can be preserved.
Retained PHP must have a specific engine or extension-point purpose; the original fallback remains available for reference comparisons.
Moving getEnum's typed return to a closure changes both the caught exception and the method name in its message when a factory returns an invalid object.
A separate boundary case records why that small engine boundary remains PHP.

[Direct bag reads](#parameter-and-input-bag-reads) select a value in one lookup on concrete bags. The scoped path reads the property twice on a hit so subclasses observe both getter calls.
Conversions still call overridden get and filter methods, with the same argument counts.
Return-by-reference overrides are dereferenced before checking for null, preserving the conversion exception.
No native error retries the operation through PHP.

Nested filtering uses an explicit vector of owned traversal frames rather than recursive native calls.
Each frame keeps a foreach snapshot and the current PHP item alive across callbacks.
A transient set tracks only active reference identities, so cycles stop while repeated sibling references are still visited.
Zend performs copy-on-write and typed-reference assignment; this preserves partial mutations when a later callback throws.
The C bridge adds only the missing Zend bitwise primitive, not filter policy.
A 2,000-level array, shared references, reference-backed flags and callback reentry are covered.
No performance gain is claimed before measurement against production-configured PHP.

## InputBag boundary

| Surface | Rust responsibility | Retained PHP or Zend boundary |
| --- | --- | --- |
| get | Default validation before lookup, self-sentinel identity and stored scalar/Stringable validation | First-class parent scope through a closure, original union return coercion and error formatting |
| set | Scalar/array/Stringable acceptance before publication | [Ordinary writes](#request-bag-cloning) run directly in the setter, preserving typed references and destructor reentry |
| add | Ordered traversal with a live foreach item and calls to set | The existing PHP method signature and key coercion |
| replace | Clear-before-add sequencing, including exceptions and reentry | Direct property reset through a scoped callback |
| getInt, getBoolean, getString | Native conversion selection and InputBag-specific validation/errors | Zend filtering/string conversion and original typed returns |
| filter | Raw lookup, explicit array-flag validation and shared native traversal | Zend filter semantics, bitwise coercions and InputBag error classes/messages |
| getEnum | Uses native get through the existing parent implementation | Original conversion wrapper and both previous exceptions |

The shared filter implementation selects ParameterBag or InputBag policy with a Rust enum.
InputBag reads the raw stored value through has/all rather than get, requires explicit array flags, and leaves object filtering to Zend.
Array-flag validation still precedes callback validation and reference-backed flag mutations.
It does not inherit ParameterBag's implicit array flags or early object rejection.

Bulk writes remain incremental: a later invalid value or throwing destructor preserves completed writes and prevents subsequent writes.
Replacement publishes the empty property before destructors run, so a reentrant write survives the following add.
The Rust iterator keeps the current value alive until the next iteration and reads referenced entries when reached, including changes made by an earlier destructor.
An empty add does not initialize an unset property; replace does.
Stored cycles remain visible to Zend's collector.

InputBag get retains its PHP union return check: a Stringable conversion failure produces a TypeError whose previous exception is the original conversion failure.
The enum wrapper also remains PHP to keep its complete exception chain.
These are engine boundaries, not additional PHP policy loops.

## HeaderBag and ResponseHeaderBag boundary

| Surface | Rust responsibility | Retained PHP or Zend boundary |
| --- | --- | --- |
| Header lookup, names, values and rendering | Byte-preserving normalization, strict membership, key enumeration, ordering and traversal | Virtual all/set calls, Zend string conversion, array sorting and formatting |
| Construction, add, set, replace and remove | Ordered calls, replacement/append decisions, cache invalidation and partial-write sequencing | Scoped typed property reads, assignments, appends and unsets |
| Cache-Control | Plain directive parsing, conservative response defaults, token validation, cached token formatting and invalidation | Protected overrides, property storage and HeaderUtils for quoted/escaped syntax |
| HTTP dates | Selection of the three HTTP formats, RFC 850 century adjustment, invalid-date and weekday rejection | PCRE captures, DateTimeImmutable parsing, current UTC year and the original exception |
| Response headers and cookies | Original-name mapping, cookie selection/serialization, format validation and domain/path pruning | Cookie objects and factories, direct nested setCookie assignment and engine array operations |
| Date repair and clearing | Initialization/removal decisions and virtual method sequencing | The existing gmdate call and Cookie construction |

The public and protected PHP signatures are unchanged, and overrides remain virtual with the original argument counts.
Header keys are byte strings, including non-UTF-8 bytes and NUL; the native path only maps ASCII uppercase and underscores.
Persistent headers, directives, token caches, names and cookies remain in PHP properties visible to Zend's garbage collector.
Scoped property callbacks preserve hook counts, typed references and destructor reentry; Rust does not acquire a property reference before a write.
Failures keep preceding mutations and propagate the same exception without retrying through PHP.

Array traversal and policy run in Rust.
A scoped PHP generator handles foreach on non-array values introduced by a subclass, preserving PHP iteration visibility and diagnostics.
[Header lookups](#request-and-response-header-lookups) use live maps for ordinary reads. Count, the anonymous ArrayIterator, setCookie's nested assignment and clearCookie's constructor call remain engine boundaries.
HeaderUtils and Cookie have their own slices below, including quoted cache directives and Content-Disposition formatting.
No new Symfony public API is added, and no speedup is claimed before measurement.

### Direct header writes

`HeaderBag` and `ResponseHeaderBag` objects of these exact classes use one native call to remove a header or to write `Cache-Control`, `ETag`, `Last-Modified` or `Expires`. [Rust](src/http_foundation/response/directives.rs) parses the line, computes the default directives and publishes every related map together. Subclasses, quoted directives, cookies, the repaired `Date` and non-string rows keep the ordered path above. A new response also accepts lists of lines and lists restored by `unserialize()`, as the HTTP cache provides.

[Added tests](tests/ResponseHeaderWritesTest.php) run on both backends. A local comparison of 200,000 random sequences found no difference in the headers, spellings, directives and token cache. Medians on an Apple silicon machine, in nanoseconds:

| Operation | PHP | Before | Now |
| --- | ---: | ---: | ---: |
| Set `Cache-Control` | 1193 | 6468 | 564 |
| Set `ETag` | 381 | 3221 | 212 |
| Remove a response header | 160 | 723 | 64 |
| Remove a request header | 82 | 257 | 59 |
| Set a list on a request | 106 | 603 | 91 |

The earlier path passed PHP closures to Rust for each of these operations and was slower than PHP. Writing `Cache-Control` on a request and parsing quoted directives still use that path and remain slower.

## ServerBag and FileBag boundary

| Surface | Rust responsibility | Retained PHP or Zend boundary |
| --- | --- | --- |
| ServerBag getHeaders | Ordered header extraction, content-header selection, Basic/Digest/Bearer precedence and credential synthesis | Scoped property reads/writes, Zend scalar/Stringable coercion and permissive Base64 fallback |
| FileBag set, add and replace | Validation, incremental writes, clear-before-add sequencing and protected conversion calls | Parent assignment, original signatures and constructor's virtual replace call |
| Upload conversion | Exact file-key recognition, strict no-file status, recursive mapping, list-only filtering and key preservation | UploadedFile construction, protected overrides and Zend array operations |
| PHP upload-array repair | Field selection, traversal and nested normalization, including full_path | Scoped offset reads and isset preserve warnings, ArrayAccess and reference behavior |

FileBag reuses the native replacement operation already validated for InputBag. `FileBag::add()` is a PHP loop again: each file goes through the PHP method `set()`, so Rust only added a call. A refused file took 36% longer than in PHP, and now takes about 5% longer.
Recursive conversion still calls protected PHP extension points at every level; it is not replaced with an opaque traversal that bypasses overrides.
UploadedFile remains a PHP dependency, including its constructor, filesystem checks and error semantics.
No new public or protected Symfony API is added.
Server extraction reads the parameters property directly and does not route through overridden get methods.
Authorization values remain alive through credential encoding, preserving the PHP local-variable lifetime when Stringable conversion removes its own property and its destructor mutates a username object.
All persistent values remain Zend-owned.

## Initial request headers

A concrete `ServerBag` with a dense map can extract the headers in one Rust scan.
The extension copies only the selected values into a new Zend array. It strips the exact `HTTP_` prefix, keeps null content fields and skips empty content strings.
Zend converts numeric keys and keeps the first insertion position on collisions. The source cursor and references remain with the caller.
Canonical Basic credentials split at the first colon. Explicit server credentials take precedence and an existing Authorization field survives.
Noncanonical Base64, Digest publication, redirects, synthetic credential headers and observable conversions use the ordered callback path.
A request-local flag remembers resolution of the two prefix functions after reaching an HTTP field. Worker startup for each request resets the flag. No PHP value survives the call in Rust.

An empty concrete `HeaderBag` can accept a map of string or null values in one assignment.
Rust normalizes each byte and Zend creates the one-element lists. Cache-Control, lists, numeric input keys, coercions, populated bags and overrides keep the calls to `set()` in input order.
This lets a converting object see all preceding writes. Only a fresh concrete `FileBag` with no uploads skips the empty replacement. Subclasses retain their virtual calls.
The borrowed bucket view rejects packed arrays and holes. The input roots the data throughout the scan and the private output cannot release the final owner of an input object. No user callbacks run during this borrow.

Seven new boundary cases add 23 assertions in each mode. Disabling native key normalization in a temporary build failed two of them. The restored release matched the pinned sources on 12,000 generated maps with CLI OPcache both enabled and disabled.
The two modes agreed on all 2,425 HttpFoundation tests, including the 14 inventoried skips on this machine, and on 2,526 supplemental cases with 9,585 assertions.
The local PHPStan comparison found no additional diagnostics across the 74 changed PHP sources.
On the fork, the PHP 8.4 job now runs PHPUnit before enforcing the return type result. The private Predis adapter declares `mixed` to retain the client response.
The dependency matrix retries a zero-byte Composer ZIP once from the same lock file with the download cache disabled. A local HTTP server verified recovery and persistent failure in both dependency modes.

### HeaderBag constructor arguments

The [Zend bridge](src/zend_bridge.c) passes the live bag and header array to [Rust normalization](src/http_foundation/headers/initial.rs) in a regular Zend call frame. PHP still resolves the helper in its original namespace. Both arguments retain their names, types and sensitive parameter attributes. The helper validates the array before borrowing it, preserves the original type error and never retains the input map.

The [JIT probe](integration/initial-headers.php) checks 4,096 constructions per backend before and after preload. It alternates scalar, list, colliding and binary names and verifies that later writes to a referenced input cannot alter published values. It also checks named and direct calls on the extension. A separate prototype that changed the argument error failed this check. On macOS arm64 with PHP 8.5.6, the reference, PHP adapter, previous extension and new extension agreed on 12,000 generated maps per CLI mode with OPcache off, on and tracing JIT enabled. Ordinary and preloaded FPM each matched the pinned output for 16,384 sequences per backend.

The [request creation measurements](benchmarks/request-creation.php) for `cfcd90091b` below use median nanoseconds per operation across 11 alternating rounds of 72,000 calls with CLI OPcache. The previous build is `d94ce1fa5b`. The final column counts rounds faster than the pinned PHP sources.

| Operation | PHP | Previous extension | Extension | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| `headerOne` | 176.5 | 165.9 | 150.6 | 11/11 |
| `headerInitial` | 607.7 | 301.9 | 284.9 | 11/11 |
| `headerMany` | 4334.8 | 1381.0 | 1358.0 | 11/11 |

The full strict comparison kept all 647 workloads. Over five rounds of 3,000 operations, the extension had lower medians in 642 cases including 3 of the three above. The performance gate remains open.

### Native HeaderBag construction

The [native constructor](src/zend_bridge.c) keeps the public `__construct(array $headers = [])` signature. Empty calls leave the object alone, even on an uninitialized lazy object. For an exact HeaderBag with an ordinary empty array, [Rust](src/http_foundation/headers/initial.rs) normalizes all fields in a separate map. The constructor installs it once the entire input qualifies. Input references stay with Zend.

A single eligible Cache-Control field is parsed in PHP after the normalized headers become visible. Duplicate spellings, conversions and subclass overrides can expose intermediate writes. Those cases replay the ordered setters, including partial state if a setter throws. Repeated construction on a populated bag also retains previous fields. The [PHP trait](../src/Symfony/Component/HttpFoundation/Internal/HeaderBagConstructor.php) keeps the PHP path available without the extension and calls Rust normalization on debug builds, with preload or after late loading. Assigning the simple map directly in this trait avoids an extra PHP call.

Empty header rendering uses Zend's empty string. Response bags still inspect cookies when the ordinary fields are empty. Directive reads reuse the existing Zend string and distinguish a missing key from a present null. The check for a built-in `strtolower` in HeaderUtils is repeated when the function table grows and resets on each request. It stores only the table size.

[Nine new tests](tests/HeaderBagConstructorTest.php) check arguments, errors, lazy objects, references, repeated construction, cache parsing, overridden getters and cookie-only responses. Breaking cache classification and empty rendering in an isolated copy caused 20 failures among 45 focused cases. The original tests were unchanged.

A local comparison exercised 16,384 sequences including binary names, collisions, sparse lists, duplicate cache directives, replacements and cycles. They agreed with the pinned PHP build in CLI with OPcache off, on and under tracing JIT, after loading the extension late, and in reused FPM workers with and without preload. Another 64 requests per worker varied the order of local function declarations. PHP 8.5.14 debug matched the same header sequences and passed 103 focused tests before and after preload.

The table reports median nanoseconds per operation on macOS arm64 with PHP 8.5.6 and CLI OPcache. Eleven rounds alternated the order of the three builds. Each round used 4,300 operations for creation and rendering, 4,150 for cache and combination, and 3,600 with preload. The final column counts paired wins over pinned PHP.

| Mode | Workload | Pinned PHP | Extension at `1e149158dc` | Current | Faster rounds |
| --- | --- | ---: | ---: | ---: | ---: |
| Regular | headerEmpty | 68.5 | 67.8 | 59.0 | 11/11 |
| Regular | headerOne | 178.8 | 155.2 | 120.5 | 10/11 |
| Regular | headerInitial | 620.4 | 300.3 | 260.4 | 11/11 |
| Regular | headerMany | 4,441.6 | 1,415.0 | 1,363.5 | 11/11 |
| Regular | requestServer | 2,185.1 | 1,352.2 | 1,295.3 | 11/11 |
| Regular | renderHeadersEmpty | 84.0 | 75.3 | 69.4 | 11/11 |
| Regular | header combine | 193.6 | 173.6 | 155.9 | 11/11 |
| Regular | rawDirectiveString | 60.9 | 52.6 | 51.8 | 11/11 |
| Regular | policyNoDirective | 52.1 | 44.2 | 43.1 | 11/11 |
| Preload | headerEmpty | 74.9 | 70.6 | 70.8 | 8/11 |
| Preload | headerOne | 191.3 | 162.8 | 164.4 | 8/11 |
| Preload | headerInitial | 672.8 | 310.0 | 323.8 | 11/11 |
| Preload | headerMany | 4,919.5 | 1,485.5 | 1,520.8 | 11/11 |
| Preload | renderHeadersEmpty | 88.7 | 78.4 | 73.0 | 11/11 |

The ordinary runs recorded lower medians than PHP in all 56 creation and rendering cases and all 72 header and cache cases. With preload, the four constructor cases beat PHP but had slightly higher medians than the previous extension. The preloaded creation and rendering group recorded 50 gains out of 56 against PHP. Both extensions trailed PHP on `localeDefault`, `localeExplicit`, `localePreserved`, `routeFormatAbsent`, `routeFormatNull`, `routeFormatCached`.

### Request creation measurements

The `--request-creation` group verifies loaded classes and compares SHA-256 digests of the ordered results across PHP and Rust processes. The snapshots replace only the two request clocks with their types.
The strict comparison measured lower native medians on 11 of 18 added cases and 108 of 120 earlier cases over seven rounds of 10,000 calls.
The following 19 cases kept the performance check open.

`stack main`, `stack empty`, `early`, `one attribute`, `virtual expression`, `inputInitial`, `requestEmpty`, `requestServer`, `createRoot`, `createAbsolute`, `createPost`, `createAuth`, `stackMain0`, `popEmpty`, `stackCreateEmpty`, `limit reset 1`, `map 1`, `virtual 1`, `virtual 2`.

The separate comparison below used PHP 8.5.6 on macOS ARM64, CLI OPcache and release builds in alternating fresh processes. Values are median nanoseconds per operation. The last column counts paired rounds faster than pinned PHP.
Each of 11 rounds timed 10,000 calls per operation and 2,000 for the three 37-header cases. PHP comes from `42c5c3beed` and the previous extension from `5aaee26622`. The measurements include bag construction and destruction where applicable.

| Operation | PHP | Previous extension | Current extension | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| Extract from empty input | 92.4 | 945.4 | 59.1 | 11/11 |
| Extract one header | 151.1 | 1,432.0 | 121.7 | 11/11 |
| Extract five headers | 521.1 | 6,180.9 | 221.0 | 11/11 |
| Extract 37 headers | 2,183.6 | 19,287.6 | 882.9 | 11/11 |
| Extract with Basic auth | 744.6 | 7,504.0 | 424.3 | 11/11 |
| Empty HeaderBag | 77.6 | 117.4 | 75.3 | 9/11 |
| HeaderBag with one header | 185.2 | 852.9 | 163.9 | 11/11 |
| HeaderBag with five headers | 604.9 | 3,747.5 | 298.1 | 11/11 |
| HeaderBag with 37 headers | 4,229.1 | 25,842.8 | 1,349.3 | 11/11 |
| Empty FileBag | 121.9 | 376.8 | 93.7 | 11/11 |
| InputBag with one value | 83.1 | 82.0 | 83.3 | 4/11 |
| Empty Request | 1,064.8 | 3,405.4 | 2,077.9 | 0/11 |
| Request with server parameters | 2,097.7 | 12,570.9 | 2,569.5 | 0/11 |
| Create root path | 2,657.8 | 15,827.4 | 5,735.8 | 0/11 |
| Create absolute URL and query | 3,292.8 | 17,965.7 | 7,651.4 | 0/11 |
| Create POST | 3,043.8 | 17,470.6 | 6,450.6 | 0/11 |
| Create with 37 headers | 8,448.9 | 52,626.1 | 8,217.1 | 11/11 |
| Create with credentials | 3,714.3 | 21,540.8 | 8,176.5 | 0/11 |

The following operations still matched or exceeded PHP time in the focused comparison.

`InputBag with one value`, `Empty Request`, `Request with server parameters`, `Create root path`, `Create absolute URL and query`, `Create POST`, `Create with credentials`.

The [request preparation comparison](#request-preparation-and-bag-publication) below measures the next change to initialization and URI assembly.

## Request construction from globals

For an ordinary server array, Rust reads the method as bytes. Only exact `PUT`, `DELETE`, `PATCH` and `QUERY` consume the input stream. A reference is read again on every call. A non-array server or an execution observer keeps the scoped offset read. Both paths share the same PHP call site for `request_parse_body()`, error suppression and the `RequestParseBodyException` fallback.

The typed factory boundary still checks the live superglobals before construction. With a custom factory the cached base-class callback captures no arguments or factory object. Rust releases the callable before checking the result so an exception from cleanup takes precedence. A subclass may inherit all six bag setters. A redeclared property keeps the callback sequence. The promoted array write runs directly only when the loaded constructor is the extension's own handler.

A fresh, exact `FileBag` can map a batch of flat `UPLOAD_ERR_NO_FILE` rows to null values in Rust. One nested, malformed or actual upload sends the entire batch through the normal conversion before any write. The fast path checks the two key lookups for local function overrides and retains their resolution only for the current PHP request.

The [boundary tests](tests/DirectRequestGlobalsTest.php) cover factory reentry, late static scope, malformed globals, upload keys and array offsets with side effects. The [JIT probe](integration/request-globals.php) alternates 4,096 requests on each backend with early and late function declarations, with and without preload. An isolated build that parsed every method failed all four native runs. The unchanged HttpFoundation suite matched on 2,425 cases, 4,657 assertions and the same 14 optional skips. The lifecycle checks include PHP-FPM multipart and empty fields.

### Warm creation from globals

The [benchmark](benchmarks/request-globals.php) checks the resulting class and bags outside each timed loop. On macOS arm64, PHP 8.5.6 CLI with OPcache and no preload, `--request-globals --request-creation --rounds 31 --iterations 8192` recorded lower medians in all 70 selected cases against `42c5c3beed`. The table covers the 12 globals cases in nanoseconds per operation. These iterations reuse a process and its loaded classes. The small difference for the custom factory needs independent replication. Measure full pages separately with the [storefront runner](README.md#storefront-page-performance).

| Scenario | PHP | Native | Time saved |
| --- | ---: | ---: | ---: |
| `globalsEmpty` | 1,187.8 | 925.7 | 22.1% |
| `globalsGet` | 1,205.6 | 1,040.0 | 13.7% |
| `globalsStore` | 1,494.5 | 1,093.6 | 26.8% |
| `globalsPost` | 1,502.8 | 1,094.3 | 27.2% |
| `globalsHeaders` | 6,990.7 | 2,884.5 | 58.7% |
| `globalsFiles` | 2,244.8 | 1,459.8 | 35.0% |
| `globalsReference` | 1,502.4 | 1,096.4 | 27.0% |
| `globalsBinary` | 1,499.8 | 1,099.4 | 26.7% |
| `globalsLower` | 1,505.3 | 1,098.4 | 27.0% |
| `globalsParseFallback` | 1,832.2 | 1,550.9 | 15.4% |
| `globalsDerived` | 1,484.8 | 1,092.5 | 26.4% |
| `globalsFactory` | 1,573.3 | 1,522.3 | 3.2% |

## Request construction boundary

| Surface | Rust responsibility | Retained PHP or Zend boundary |
| --- | --- | --- |
| initialize | Bag publication order and stopping after a failed publication | Bag constructors, property setters, writingBags try/finally and direct cache resets |
| duplicate | Null-versus-empty replacement selection, bag order and header refresh only when replacing the server bag | [Bag cloning](#request-bag-cloning), property writes, writingBags try/finally, direct cache resets and static return check |
| Duplicate format | Attribute inheritance and fallback through virtual format methods | Scoped attribute-property access and original argument counts |
| Request factory | Factory selection, result validation and callable release before validation | Closure conversion, late static construction, original arguments and PHP static return enforcement |

The constructor still invokes the virtual initialize method.
The [clone adapter](#request-bag-cloning) now shares the Rust copy order with bag replacement and retains the PHP guard.
The same guard surrounds native initialization and replacement; it is reset even when file validation or a property hook throws.
The native path does not roll back earlier bag assignments after an exception.
A self-removing factory releases its captured callable before checking the result, preserving a destructor exception and its previous-exception chain.
Request retains the direct PHP operations inventoried below; its session, locale and rendering policy is implemented in the final Request slice.

### Subrequest bag replacement

[Request duplication](../src/Symfony/Component/HttpFoundation/Request.php) clones the original bags first. A null argument keeps the cloned bag and an empty array creates a fresh one. When at least one of query, body, attributes or cookies changes, [Rust](src/http_foundation/request/bags.rs) applies the replacements in that order through the verified layout. [A scoped writer](src/http_foundation/request.rs) preserves property hooks on subclasses. File validation and the subsequent server and header assignments stay in the original PHP frame. A failed publication never restarts the sequence. The write guard is restored on failure.

Rust compares the two attribute maps for `_format` key presence. A null value counts as present. The original PHP calls perform any transfer, then resolve the cached format separately. For custom attribute bags and request subclasses, Rust holds local copies of both request handles for the duration of the callbacks. PHP clears their shared references in `finally` so exception arguments cannot keep the requests alive. Older adapters can still call the original extension entry points. With an older extension lacking `SYMFONY_RUST_SCOPED_DUPLICATE`, the current adapter uses the ordinary PHP replacement and format code.

The [lifetime checks](tests/RequestDuplicateLifetimeTest.php) hold the exception while observing weak references after a query setter, file validation or format lookup fails. All three reproduced the previous extension's retention. The same 85 focused tests now pass on the pinned PHP sources, the branch without the extension and the new extension. The [public call report](PERFORMANCE.md#foundation-calls) includes successful subclass duplication and rejected files, including cases where the extension is slower.

The [73 tests](tests/RequestReplacementsTest.php) exercise all 64 replacement masks, reference lifetimes, a failed upload and the distinction between an absent key and a falsey format. They matched the PHP reference, both adapters, the previous extension and debug PHP. The [JIT comparison](integration/request-replacements.php) checks 4,096 duplications per run, including subclasses and malformed inputs. Inverting key selection in an isolated Rust build failed at the first iteration with and without preload. The CLI and FPM lifecycle checks and 155 HttpFoundation reports matched.

The [benchmark](benchmarks/request-replacements.php) checks bag identity and values before and after timing. With macOS arm64, PHP 8.5.6 CLI, OPcache and no preload, `--request-globals --request-replacements --rounds 31 --iterations 8192` produced lower native medians on all 54 selected operations. An earlier run had one slower control, `virtual expression` at 257.4 ns versus 255.0 ns. An independent 31-round run of 65,536 calls measured 253.8 ns against 255.1 ns. Treat that matcher as a tie. All twelve replacement cases also improved against the prior extension at `e28a4fba30` over 15 alternating rounds. Times below are nanoseconds per operation against the pinned PHP revision.

| Scenario | PHP | Native | Time saved |
| --- | ---: | ---: | ---: |
| `duplicateNone` | 1,012.2 | 826.9 | 18.3% |
| `duplicateQuery` | 1,102.9 | 885.9 | 19.7% |
| `duplicatePost` | 1,097.0 | 886.2 | 19.2% |
| `duplicateRoute` | 1,100.2 | 883.7 | 19.7% |
| `duplicateCookies` | 1,095.0 | 888.0 | 18.9% |
| `duplicateFile` | 1,915.4 | 1,291.2 | 32.6% |
| `duplicateServer` | 1,499.5 | 1,153.0 | 23.1% |
| `duplicateAll` | 2,078.4 | 1,478.8 | 28.8% |
| `duplicateFormat` | 1,120.2 | 945.3 | 15.6% |
| `duplicateOverride` | 999.0 | 848.4 | 15.1% |
| `duplicateNull` | 1,046.7 | 879.8 | 15.9% |
| `duplicateCached` | 973.7 | 814.5 | 16.3% |

### Request bag cloning

[Request](../src/Symfony/Component/HttpFoundation/Request.php) keeps its public `__clone()` method and restores the write guard in `finally`. [Rust](src/http_foundation/request/bags.rs) validates every slot before the first write. It asks Zend to clone each standard bag and invoke its setter in query, request, attributes, cookies, files, server and headers order. Session and content remain shared. Rust reads each slot again after the preceding hook. A pending exception ends the operation without replay.

Only class metadata survives between calls. Separate entries for Request and one subclass expire at request shutdown. A subclass can reuse the native loop when it inherits the original clone method and all seven properties unchanged. Binding finishes in a local array before publication, so an unsupported subclass cannot corrupt the previous layout. For overridden format methods, the [format adapter](src/http_foundation/request.rs) uses stack arguments and resolves the actual public methods on every call.

Uninitialized properties, references, lazy bags, custom clone handlers, overridden hooks and observed execution keep the original PHP sequence. A throwing header clone leaves earlier writes visible. [Four clone tests](tests/RequestBagCloneTest.php) cover shared input, session identity, throwing handlers and setter order. Skipping the first native copy in a separate build failed two tests with and without preload.

The first write after cloning exposed the cost of creating two closures for every `InputBag::set()`. [Rust](src/http_foundation/input_bag.rs) now recognizes null, scalars and arrays directly. [InputBag](../src/Symfony/Component/HttpFoundation/InputBag.php) assigns them inside `set()` so Zend separates arrays, checks typed references and runs destructors in the original frame. Objects and invalid inputs keep their existing validation. [Three write tests](tests/InputBagPlainWriteTest.php) include a destructor trace check that failed on the preceding extension.

The release and debug builds passed 122 focused cases with and without preload. The AddressSanitizer build passed both native runs. The [replacement loop](integration/request-replacements.php) also completed 4,096 iterations with the tracing JIT. All 169 HttpFoundation reports matched between PHP and Rust, including 5,525 cases and the same 14 upstream skips per backend. CLI and reused FPM worker checks, the cached Doctrine and Twig controller and Composer rollback checks passed.

#### Earlier clone implementation

Local comparisons matched 16,384 clone sequences plus 16,384 write and partial clone sequences in each of six CLI configurations. The comparisons include conversion diagnostics, uninitialized properties, lazy headers and cycles. Each FPM worker matched on 16,384 clone sequences over 64 requests, with and without preload.

The [clone](benchmarks/request-clones.php), [locale](benchmarks/request-locales.php), [format](benchmarks/request-formats.php) and [network](benchmarks/request-network.php) cases ran in 11 alternating rounds of 8,000 operations on macOS arm64 with PHP 8.5.6 and OPcache. The focused comparison of cloning, locales, formats and network reads measured 91 lower medians out of 91 at ordinary startup and 90 of 91 with preload. Cases without a gain under preload were `localeChildPreserved`. A separate preloaded run of `localeChildPreserved` with 42,000 operations per round measured 61.84 ns with the extension and 62.30 ns in PHP. The extension was faster in 11 of 15 rounds. The tables show median nanoseconds per operation and the number of rounds faster than pinned PHP.

#### Request clones at ordinary startup

| Case | Pinned PHP | `51c2b7600f` | New build | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| `cloneEmpty` | 659.09 | 657.66 | 554.65 | 11/11 |
| `cloneSharedInput` | 675.23 | 673.59 | 571.54 | 11/11 |
| `cloneSession` | 708.24 | 688.05 | 571.67 | 11/11 |
| `cloneHeaders` | 766.60 | 720.41 | 605.15 | 11/11 |
| `cloneThenWrite` | 800.38 | 970.73 | 634.47 | 11/11 |
| `localeClone` | 743.77 | 718.41 | 622.21 | 11/11 |

#### Request clones with OPcache preload

| Case | Pinned PHP | `51c2b7600f` | New build | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| `cloneEmpty` | 659.09 | 657.11 | 558.07 | 11/11 |
| `cloneSharedInput` | 691.48 | 674.29 | 575.12 | 11/11 |
| `cloneSession` | 725.47 | 702.93 | 588.17 | 11/11 |
| `cloneHeaders` | 778.97 | 728.19 | 608.96 | 11/11 |
| `cloneThenWrite` | 802.86 | 1015.01 | 677.98 | 11/11 |
| `localeClone` | 743.12 | 737.51 | 630.84 | 11/11 |

The full macOS comparison measured 731 lower native medians out of 731 in five rounds of 3,000 operations and 731 of 731 in seven rounds of 3,600 operations. Both local runs passed the strict comparison. The cross-platform check remains open.

### Inherited request formats and bulk writes

[Rust](src/http_foundation/request/bags.rs) checks the six empty properties before constructing the first bag. A partial initialization, a lazy request or an overridden setter keeps the PHP path. Cloning checks all seven bags separately because headers already exist and the copy order differs. Zend still calls the constructors, clone handlers and setters.

A subclass inheriting the original clone and format methods can use the same format decision as Request. The [property check](src/values.rs) shared with [Container](DEPENDENCY_INJECTION.md#retrieval-measurements) validates the declaring class, protected array type, absence of hooks and position in the live class table. The extension retains that position only for this PHP request. Each duplication reads the current maps from both bags. An explicit null prevents copying the source attribute. Overridden methods and custom attribute bags keep the scoped callbacks.

[InputBag and FileBag](src/http_foundation/input_bag.rs) use fixed argument slots for bulk writes on the concrete classes. A subclass still receives virtual calls. [File validation](src/http_foundation/file_bag.rs) skips the object check for scalars and keeps the original invalid-value callback. A failed replacement still runs through `replace()`, `add()` and `set()`. The preceding writes and PHP exception remain observable.

[Raw samples](performance/request-inheritance.csv) compare pinned Symfony `42c5c3beed`, the previous extension `86a4b5fdd9` and each of two successive builds on PHP 8.5.6 NTS, macOS arm64, with CLI OPcache on and JIT off. Fifteen rounds rotated the order of three fresh processes per workload. The [clone](benchmarks/request-clones.php) and [replacement](benchmarks/request-replacements.php) cases used 12,000 calls per round. The two [public calls](benchmarks/component-calls.php) used 10,000. The table gives median nanoseconds per operation from the final comparison.

| Case | Symfony PHP | Previous extension | `45323f4baf` | Saved vs PHP | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: |
| `cloneEmpty` | 678.1 | 633.4 | 633.0 | +6.65% | +0.06% |
| `duplicateNone` | 976.9 | 854.6 | 866.3 | +11.32% | -1.37% |
| `duplicateAll` | 1,980.0 | 1,572.7 | 1,572.4 | +20.58% | +0.02% |
| `duplicateSubclass` | 1,229.5 | 1,786.3 | 1,096.2 | +10.84% | +38.63% |
| `duplicateFileError` | 1,383.2 | 3,383.3 | 2,943.3 | -112.79% | +13.01% |

The first build, `53173a4090`, looked up the parameters property by name on both bags. Its twelve ordinary duplication medians exceeded the previous extension by 3.02% to 5.72%. After reusing the position, all twelve were within 1.37% of the previous extension in the second run. The final build beat PHP in 18 of 19 cases. Invalid files still cost more than twice as much as PHP. The [component suite](PERFORMANCE.md#http-foundation) measured lower medians on 766 of 766 workloads. The [public calls](PERFORMANCE.md#foundation-calls) use separate samples and include the fork with the extension disabled. Only 10 of these 21 calls were faster than pinned PHP. The component performance gate remains open.

Both modes matched across 169 suites with 5,525 cases, 25,455 assertions and the same 14 upstream skips per mode. The debug and AddressSanitizer builds each passed 129 focused cases and [4,096 replacements](integration/request-replacements.php) before and after preload. Separate CLI comparisons matched 16,384 clone sequences and 16,384 write sequences in each of five configurations. Reused FPM workers matched 16,384 clone sequences over 64 requests with and without preload.

### Request compatibility measurements

[All paired samples](performance/request-compatibility.csv) cover 15 rounds on macOS arm64, PHP 8.5.6 NTS, CLI OPcache on and JIT off. Each round rotated the order of pinned Symfony `42c5c3beed`, the previous extension and adapter `faaf6d19e9`, and `f9f3199808`. Values below are median nanoseconds per operation. Positive percentages indicate less time.

The [clone](benchmarks/request-clones.php) and [replacement](benchmarks/request-replacements.php) cases used 12,000 calls per round. The [subclass and failed file](benchmarks/component-calls.php) cases used 10,000. The setter cases used 500 warmups and 30,000 timed calls with header mask 2 and `REMOTE_ADDR` set to `192.0.2.1`. Each case checked the final list and mask. The mixed input was `['REMOTE_ADDR', 'private_ranges', 'PRIVATE_SUBNETS']`.

| Input | Symfony PHP | Previous extension | Current extension | Saved vs PHP | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: |
| `proxy_empty` | 64.3 | 677.0 | 63.7 | +1.0% | +90.6% |
| `proxy_literal` | 75.5 | 683.6 | 78.3 | -3.7% | +88.5% |
| `proxy_private` | 114.9 | 923.5 | 116.3 | -1.2% | +87.4% |
| `proxy_remote` | 137.5 | 990.2 | 138.3 | -0.6% | +86.0% |
| `proxy_both` | 198.9 | 1,286.3 | 199.2 | -0.2% | +84.5% |
| `cloneEmpty` | 688.4 | 580.5 | 645.9 | +6.2% | -11.3% |
| `cloneThenWrite` | 838.1 | 661.9 | 738.9 | +11.8% | -11.6% |
| `duplicateNone` | 979.9 | 801.4 | 872.2 | +11.0% | -8.8% |
| `duplicateAll` | 2,028.7 | 1,494.0 | 1,582.5 | +22.0% | -5.9% |
| `duplicateSubclass` | 1,246.3 | 2,664.4 | 1,792.7 | -43.8% | +32.7% |
| `duplicateFileError` | 1,403.3 | 3,584.7 | 3,436.3 | -144.9% | +4.1% |

The [standard report](PERFORMANCE.md#http-foundation) measured lower medians than pinned PHP on all five clone and twelve replacement cases. The previous C loop still wins on ordinary clones. The [public calls](PERFORMANCE.md#foundation-calls) include more difficult paths. Subclasses retain virtual format calls and the failing file case still builds the PHP exception. The setter itself now runs in PHP, so differences from pinned PHP on that operation should be treated as timing variation.

## Request URI creation boundary

| Surface | Rust responsibility | Retained PHP or Zend boundary |
| --- | --- | --- |
| URI validation | Ordered scheme, userinfo, backslash, control-byte and relative-path checks | Zend parse_url; the shared private isHostValid adapter now delegates policy to Rust |
| Server parameters | Host, scheme, port and authentication precedence; ordered publication | Defaults and clock calls, scoped offset assignment, unset and concatenation |
| Request parameters | ASCII method normalization, body/query selection and content-type defaults | Original method signature and server isset |
| Query string | Replacement precedence, raw-query retention and reconstruction selection | Suppressed parse_str with html_entity_decode, array_replace and http_build_query |
| Final construction | Passing the selected query and body to the existing native factory policy | Scoped late static factory call with original cookies, files and content |

URI and query strings remain byte strings, including non-UTF-8 input.
Validation keeps the original error ordering and exact BadRequestException messages.
Server writes remain incremental: aliases observe their original order, typed references can fail after earlier writes, and destructor exceptions stop before the next write or factory call.
Read and factory callbacks capture the live server variable by reference, so they observe preceding native decisions.
The ordered route preserves the public and protected Symfony API.
Its shared host validator uses Rust selection policy with Zend IP validation and PCRE execution. The ordered route retains PHP's URL and query codecs.

## Request preparation and bag publication

For the concrete `Request` class, Rust prepares a private server array for origin paths and simple HTTP or HTTPS URLs. This includes method normalization, authority and credential precedence, form defaults and raw query preservation. PHP still supplies clocks, input decoding and the final constructor. A warning handler can change the request factory during query decoding. The adapter checks it again before construction.

The first version accepted ordinary DNS labels and scalar or null server values. References, observable objects, subclasses and custom factories retain the ordered calls described above. The next section extends the supported addresses and query processing. Function and PCRE guards preserve the live path when its engine state matters. Worker startup and shutdown clear the request-local lookup flags.

For a fresh request, Rust selects the six input bags in publication order. A Zend bridge verifies the property layout and checks every destination before the first assignment. It accepts a concrete non-lazy receiver, backed public properties with public set hooks and loaded bag classes with compatible constructors. It never triggers autoload during binding. Zend calls the set hooks and PHP constructors. For the exact internal ParameterBag constructor the bridge shares its guarded Rust field initialization. The receiver and inputs remain rooted for the call and no class or function pointer is stored in Rust between calls. A thrown constructor stops publication at the failing bag. Header extraction still runs after server publication. Subclasses with redeclared bag properties, partially initialized requests, observers and unresolved classes retain the original scoped callbacks.

### Request bag bindings

In the [Linux run on `1bcff5bee1`](https://github.com/taciclei/symfony/actions/runs/50241836399/job/154956454588) locale updates had lower medians in 13 of 15 cases. The two remaining cases each allocated a new `Request`. An empty request took 1,055.4 ns with the extension and 969.5 ns in pinned PHP.

[Rust](src/http_foundation/request/bags.rs) resolves constructors and set hooks for all six bags before asking [Zend](src/zend_bridge.c) to save the complete layout. Zend keeps only the exact class, bag class entries, property offsets and set hooks. Startup and shutdown both clear this metadata. Every object gets new bags. Every reuse checks the receiver, observers, lazy state and all six uninitialized properties before the first write. The PHP constructors and hooks still run in order, and a failure still stops publication.

The [native CI probe](integration/request-bag-layout.php) checks cold and warm construction, each partially initialized layout and a lazy ghost. An isolated build that omitted the final slot check failed on the prefilled server property. Local CLI checks passed on two PHP 8.5.6 builds with OPcache off, on, preloaded, using the tracing JIT and using both together. A local PHP-FPM comparison alternated two class layouts across 64 requests in a single worker per backend. All 16,384 sequences matched PHP, including missing classes, nested calls and exceptions from constructors and set hooks.

Local medians in nanoseconds per operation on macOS arm64 with PHP 8.5.6 and CLI OPcache. The [creation benchmark](benchmarks/request-creation.php) alternated the pinned sources, `1bcff5bee1` and the new extension over 11 rounds of 15,000 operations. All returned snapshots matched.

| Case | Pinned PHP | Previous extension | Cached bindings | Rounds ahead of PHP |
| --- | ---: | ---: | ---: | ---: |
| `requestEmpty` | 2,381.2 | 2,214.0 | 2,140.1 | 10/11 |
| `requestServer` | 5,012.3 | 3,142.4 | 3,115.4 | 11/11 |
| `createRoot` | 5,936.4 | 4,447.7 | 4,674.9 | 11/11 |
| `createAbsolute` | 7,124.5 | 5,662.4 | 5,526.8 | 11/11 |
| `createPost` | 6,928.4 | 5,645.5 | 5,335.7 | 11/11 |
| `createMany` | 19,816.4 | 9,870.2 | 10,027.5 | 11/11 |
| `createAuth` | 8,620.2 | 6,070.6 | 6,370.0 | 10/11 |
| `createGetParams` | 6,415.6 | 5,324.2 | 5,476.1 | 10/11 |
| `createGetMerge` | 7,382.2 | 6,502.0 | 6,411.9 | 6/11 |
| `createPort` | 7,687.0 | 5,665.9 | 5,536.4 | 11/11 |
| `createFragment` | 7,317.9 | 5,537.9 | 5,544.4 | 11/11 |
| `createIpv6` | 6,765.9 | 5,251.6 | 5,130.0 | 11/11 |
| `createNetwork` | 6,630.4 | 5,148.5 | 4,990.4 | 11/11 |
| `createPatch` | 6,220.1 | 4,789.2 | 4,513.7 | 11/11 |
| `createQuery` | 7,767.2 | 5,630.9 | 5,535.1 | 11/11 |
| `createPortRoot` | 7,198.3 | 5,162.5 | 5,362.7 | 11/11 |
| `createEncoded` | 6,638.5 | 5,334.0 | 5,288.1 | 11/11 |

The extension had lower medians than pinned PHP in 27 of 28 creation and header cases. It improved on the previous extension in 11 of 17 request construction cases. Cases without a measured gain over PHP include `inputInitial`. Cases without a gain over the previous extension include `createRoot`, `createMany`, `createAuth`, `createGetParams`, `createFragment`, `createPortRoot`.

The strict run with `--request-creation --request-locales --request-render --request-negotiation` measured lower extension medians in 121 of 125 cases over seven rounds of 10,000 calls, including 15 of 15 locale cases. The command returned status 1. The cases without a measured gain were `early`, `virtual expression`, `routeFormatCached`, `routeFormatNew`.


Host load varied during these runs. In the seven-round sample the median absolute deviation for the extension's empty request was 8.8% of its median. Treat small differences as inconclusive. The separate check below used 11 alternating rounds of 20,000 calls. The final two columns measure process CPU time with `getrusage()`. The previous timings remain in the wall-clock results above.

| Case | PHP elapsed ns | Extension elapsed ns | PHP CPU ns | Extension CPU ns |
| --- | ---: | ---: | ---: | ---: |
| `requestEmpty` | 2,259.3 | 2,116.4 | 2,259.7 | 2,115.5 |
| `requestServer` | 4,592.4 | 3,068.3 | 4,586.1 | 3,067.9 |
| `routeFormatNew` | 2,432.4 | 2,304.3 | 2,421.7 | 2,303.8 |
| `safeNewPlain` | 2,683.0 | 2,358.9 | 2,664.9 | 2,358.2 |
| `localeNew` | 2,488.8 | 2,322.4 | 2,470.4 | 2,318.3 |
| `localeNewExplicit` | 2,671.9 | 2,490.8 | 2,672.0 | 2,490.9 |

### Native request format methods

The [previous Linux run](https://github.com/taciclei/symfony/actions/runs/50246694828/job/154972247836) measured a cached route format at 38.37 ns with the extension and 35.65 ns in pinned PHP. A cache hit still entered the PHP method. The extension now registers `getRequestFormat()` and `getPreferredFormat()` on an internal trait. The [PHP trait](../src/Symfony/Component/HttpFoundation/Internal/RequestFormatMethods.php) keeps the public signatures for reference runs, preloading and temporary modules. Reflection can distinguish internal methods. Source locations, method order, private helper frames and trait lists may differ.

[Rust](src/http_foundation/request/format/direct.rs) distinguishes a reusable string, an unresolved null slot and a value that needs PHP's scoped behavior. A route accepts both the empty string and `'0'`. A preferred format must be truthy. The resolver reads the live `_format` attribute or considers the prepared Accept list in order. A caller's default never fills either cache.

[Zend](src/zend_bridge.c) checks the request layout and preserves argument coercion in the caller's mode. One inherited layout can be reused until request shutdown when both the format and attributes declarations match the parent. PHP performs hooked, lazy and aliased operations and preserves virtual calls and incremental writes. An overriding method can still throw after the first assignment. The normal native path attempts direct negotiation once, then calls the scoped helper if needed.

[Five additional tests](tests/RequestFormatDispatchTest.php) cover omitted and named arguments, references, falsey formats, inherited hooks, shadowing and lazy proxies. An isolated build that accepted every route string as the preferred format failed both the falsey route test and the [JIT probe](integration/request-formats.php). Each backend also ran 64 requests in a single PHP-FPM worker with 256 sequences per request, both with and without preloading. The sequences alternated inherited and hooked layouts, referenced preferences, invalid values and changing Accept lists. All 32,768 sequences per backend matched.

The local comparison on macOS ARM64 used PHP 8.5.6 with CLI OPcache. Each row gives the median nanoseconds per call over 11 alternating rounds of 30,000 calls. The previous version used its own Request class and extension from `d60164ec55`. All result snapshots agreed.

| Case | Pinned PHP | Previous extension | Native methods | Rounds ahead of PHP |
| --- | ---: | ---: | ---: | ---: |
| `preferredRoute` | 51.9 | 50.3 | 38.3 | 11/11 |
| `preferredAccept` | 51.8 | 50.5 | 38.3 | 10/11 |
| `preferredEmpty` | 129.3 | 83.7 | 57.3 | 11/11 |
| `preferredFirstRoute` | 1,198.8 | 1,062.6 | 1,017.4 | 11/11 |
| `preferredFirstAccept` | 4,146.2 | 2,533.9 | 2,460.0 | 11/11 |
| `routeParam` | 47.3 | 47.8 | 37.6 | 11/11 |
| `routeEmptyString` | 79.2 | 68.8 | 45.1 | 11/11 |
| `routeChildPreferred` | 51.8 | 437.2 | 38.4 | 11/11 |
| `routeFormatCached` | 47.0 | 47.4 | 35.9 | 11/11 |
| `routeChildCached` | 47.0 | 47.4 | 37.9 | 11/11 |
| `routeDefault` | 79.7 | 69.6 | 52.2 | 11/11 |
| `routeAbsent` | 79.9 | 69.0 | 45.3 | 11/11 |
| `routeNew` | 1,155.4 | 1,040.8 | 1,005.0 | 11/11 |
| `routeReset` | 102.4 | 89.4 | 67.8 | 11/11 |

The new methods measured lower medians than PHP in 14 of 14 cases and lower medians than the previous extension in 14 of 14.

The strict run with `--request-format-dispatch --request-formats --request-render --request-locales --request-creation` used seven rounds of 10,000 calls. The extension had a lower median in 139 of 141 cases. It returned status 1 for `virtual expression`, `inputInitial`.

The full `--all` comparison retained every previous case and added [eight dispatch cases](benchmarks/request-format-dispatch.php). It recorded lower medians in 533 of 563 cases, including 8 of the eight additions, over five rounds of 3,000 operations. The strict command returned status 1. Cases without a measured gain were `alternating paths`, `virtual attribute`, `virtual expression`, `target create`, `inputInitial`, `sessionAbsent`, `sessionPresent`, `sessionLazy`, `sessionGet`, `factoryRequest`, `missingRequestSession`, `matchMissing`, `matchOverrideMiss`, `policyHasMaxAge`, `policyImmutable`, `policyNoDirective`, `policyRevalidate`, `languagesCached`, `pathCached`, `parameterValue`, `parameterDefault`, `parameterNull`, `parameterReference`, `serverValue`, `serverPresent`, `inputMap`, `limit reset 1`, `limit reset 2`, `limit reset 4`, `limit reset 64`. Shared host load varied. Small differences remain inconclusive and the component performance requirement remains open.

### Request path reads and structured MIME suffixes

`Request::getStructuredSuffixFormat()` now uses a native static method at ordinary startup. The [PHP trait](../src/Symfony/Component/HttpFoundation/Internal/RequestFormatMethods.php) retains the public signature under preload and temporary loading. Both paths use the declaring class's private map. The [Rust reader](src/http_foundation/request/format/direct.rs) trims parameters only when a semicolon exists, requires the literal `application/` prefix and takes the last plus sign. Empty and unknown keys return null. Binary bytes before the suffix remain valid.

The native reader remembers which PHP functions a previous call reached. On a change to the function table it checks for namespace overrides before taking the direct path again. OPcache can share a binding between the two `substr` calls. If the first call strips parameters without reaching the key lookup, PHP establishes that binding in the original namespace. [Five scenarios](integration/request-suffix.php) compare the actual call sequence with a PHP function under the same optimizer settings before and after preload.

The [13 preloaded request readers](../src/Symfony/Component/HttpFoundation/Internal/RequestReadMethods.php) now use the same registration table as ordinary native methods. The [bridge](src/zend_bridge.c) checks the active method, its return type and its declaring class. Each request gets a bounded table of method and property metadata. Collisions cause a fresh lookup. No request object or field value is retained. The [Rust string reader](src/http_foundation/request/state.rs) follows references on each access. Lazy objects, hooks, overridden methods and uninitialized slots retain the scoped PHP behavior. PHP-only execution continues to work without the extension.

[Path preparation](src/http_foundation/request/path.rs) keeps the original Zend string when the URI is already the complete path. A slice can reuse a matching interned string. Unrecognized bytes get a request-local string. This avoids permanently interning user input. For relative paths, the base offset includes the implicit leading slash. Before a virtual base lookup Rust takes an owned snapshot of the URI so a callback can replace the source. It slices that snapshot directly and avoids an intermediate byte vector.

In the first local comparison the new preloaded readers still spent 106.1 ns on two alternating paths against 99.5 ns in PHP. After string reuse the same workload took 92.4 ns against 99.5 ns in PHP. A separate check on 19,208 combinations of binary URI bytes and base lengths matched all backends, including cases where the base lookup replaced the source URI.

The normal CI invocation passed 1,648 PHPUnit cases per backend and loading mode. The tracing JIT probes run separately. In an additional local run with tracing JIT forced across all 1,648 cases, the extension passed both modes. PHP 8.5.6 without the extension failed the ServerBag and HeaderBag property hook tests on the pinned sources and at `038c755a54`. The current PHP run reproduced both failures under ordinary startup and only the ServerBag failure under preload. No tests were removed or changed.

The registration table is static so adding adapters no longer grows the startup stack. Temporary modules copy it and disable frameless calls for their lifetime. This also avoided a misaligned Mach-O string table in a local Apple Silicon build.

[Eight additional tests](tests/RequestPathSuffixTest.php) check signatures, binary strings, conversions, exceptions, references, query removal, virtual base selection, inherited methods and calls from unrelated scopes. Selecting the first plus, ignoring the implicit slash and reading the URI in place of the path in an isolated build failed three cases. Skipping the first parameter binding failed the separate PHP comparison. CLI, JIT, temporary loading and reused FPM workers matched 16,384 sequences per configuration. PHP 8.5.14 debug passed 138 cases with and without preload.

On macOS arm64 with PHP 8.5.6, eleven rounds of 7,800 operations alternated pinned PHP, `038c755a54` and this build. The [request readers](benchmarks/request-readers.php) and [format workloads](benchmarks/request-formats.php) recorded 56 lower native medians out of 56 under ordinary startup and 56 of 56 with preload. All times are medians in nanoseconds. The last column counts individual rounds faster than PHP.

| Startup | Workload | PHP | Previous extension | Current extension | Faster rounds |
| --- | --- | ---: | ---: | ---: | ---: |
| Ordinary | `suffixNull` | 36.9 | 36.1 | 29.0 | 11/11 |
| Ordinary | `suffixJson` | 108.4 | 66.2 | 54.3 | 11/11 |
| Ordinary | `suffixParams` | 140.8 | 66.3 | 56.3 | 11/11 |
| Ordinary | `suffixAbsent` | 77.9 | 59.0 | 40.9 | 11/11 |
| Ordinary | `readerAlternatingPaths` | 99.1 | 97.9 | 87.4 | 11/11 |
| Preload | `readerInheritedExact` | 84.3 | 229.5 | 55.4 | 11/11 |
| Preload | `readerPredicates` | 194.0 | 208.1 | 117.7 | 11/11 |
| Preload | `readerInheritedPath` | 46.1 | 60.0 | 42.0 | 11/11 |
| Preload | `readerAlternatingPaths` | 99.5 | 134.2 | 92.4 | 11/11 |
| Preload | `readerAlternatingLanguages` | 140.1 | 165.8 | 125.8 | 11/11 |
| Preload | `readerFirstAccess` | 20,287.0 | 3,210.2 | 2,973.4 | 11/11 |

### Preloaded request formats and locales

OPcache can link `Request` before the extension registers its internal traits. The PHP [format readers](../src/Symfony/Component/HttpFoundation/Internal/RequestFormatMethods.php) and [locale setters](../src/Symfony/Component/HttpFoundation/Internal/RequestLocaleMethods.php) now call the same native implementation as ordinary requests when the extension is loaded. The public signatures still bind named arguments and enforce PHP types. Without the extension, the methods run the PHP implementation.

The [Zend bridge](src/zend_bridge.c) checks the active method, declaring class and receiver before using the caller's request. The setters read the string from that method's first argument. A call outside the expected method has no effect. Only method pointers are cached until request shutdown. A closure goes through the checks on each invocation. Nested calls use their own receiver.

[Rust](src/http_foundation/request/format/direct.rs) distinguishes the two format caches and preserves the difference between a route of `'0'` and a truthy preferred format. The [locale decision](src/http_foundation/request/state.rs) checks the live slots before choosing a write, activation or a scoped PHP call. A default hidden by an explicit locale does not trigger a class lookup. PHP handles property hooks, lazy objects and assignments through references. The bridge calls PHP after the Rust borrows end.

[Six new tests](tests/RequestPreloadTest.php) cover nested calls, hooks, overridden negotiation, exceptions, reflection, first-class callables and calls from unrelated methods. Deliberately binding the wrong methods in a separate build failed all six and seven existing cases under preload. A local comparison matched 16,384 sequences per configuration under CLI, JIT, late loading and on reused FPM workers with and without preload. A debug build of PHP 8.5.14 passed 127 focused cases in each loading mode. In a separate check, 512 pairs of fibers suspended inside property writes and overridden format readers. Each request kept its own locale and format, and both weak references cleared after each pair.

On macOS arm64 with PHP 8.5.6, eleven rounds of 7,800 operations alternated the order of pinned PHP, the preceding extension at `4e26bef1f2` and this build. The [locale](benchmarks/request-locales.php), [format](benchmarks/request-format-dispatch.php) and [render](benchmarks/request-render.php) workloads recorded 47 lower native medians out of 47 under ordinary startup and 46 of 47 under preload. All times below are preloaded medians in nanoseconds. The last column counts rounds faster than pinned PHP.

| Workload | PHP | Previous extension | Current extension | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| `preferredInherited` | 55.3 | 489.7 | 50.5 | 10/11 |
| `routeInherited` | 50.8 | 67.6 | 49.9 | 7/11 |
| `routeFormatAbsent` | 82.8 | 88.9 | 57.0 | 10/11 |
| `routeFormatNull` | 81.3 | 89.8 | 56.6 | 10/11 |
| `routeFormatCached` | 50.3 | 67.5 | 49.6 | 7/11 |
| `localeDefault` | 115.8 | 136.8 | 101.6 | 11/11 |
| `localeExplicit` | 112.1 | 145.9 | 99.7 | 9/11 |
| `localePreserved` | 64.7 | 70.1 | 64.2 | 8/11 |
| `localeChildPreserved` | 65.0 | 68.7 | 65.4 | 6/11 |

The six preloaded reads and writes that previously trailed PHP in the [constructor comparison](#native-headerbag-construction) now have lower medians. A follow-up with 31 rounds of 40,000 operations on the 19 locale and format workloads recorded lower native medians on all 19. The inherited request with an explicit locale remains close to parity. Its default write and read took 65.43 ns against 65.46 ns in PHP and 69.09 ns in the preceding extension. The new build beat PHP in only 13 of 31 rounds. These results do not establish a repeatable advantage for this case.

### Request bag arguments

The [Linux run on `1e16219ba9`](https://github.com/taciclei/symfony/actions/runs/50243474591/job/154961842457) recorded a 3.1% cost for empty requests after caching bag bindings. The helper still parsed seven arguments through the general extension wrapper and checked the executor's exception flag in a separate call after each publication.

[Zend](src/zend_bridge.c) checks the exact argument count and passes the seven contiguous by-value arguments to [Rust](src/http_foundation/request/bags.rs). Zend owns the call frame throughout publication. Rust checks all six arrays and the complete destination layout before the first write. Each constructor and setter still runs in PHP. Zend reports an exception directly to the Rust loop, which stops with the original exception pending. The named parameters, mixed types, boolean return and seven sensitive parameter attributes remain unchanged.

[Three tests](tests/RequestBagArgumentsTest.php) add 17 assertions per backend, covering named arguments, shared input, copy-on-write, reflection and object lifetimes after a failed file upload. A separate [CI probe](integration/request-bag-arguments.php) checks arity, invalid inputs, parameter names and redaction in the helper frame with trace arguments enabled. An isolated build swapping the first two bags and omitting the last sensitive parameter failed both checks.

Across two PHP 8.5.6 builds with OPcache disabled, enabled, using the tracing JIT and using preload, 1,280 calls matched the previous extension. The comparison used direct calls, callbacks, reflection and first-class callables. In PHP-FPM, 16,384 sequences matched PHP in long-lived workers alternating class layouts, including nested construction and exceptions.

Local medians in nanoseconds per operation on macOS arm64 with PHP 8.5.6 and CLI OPcache. The [creation benchmark](benchmarks/request-creation.php) alternated the pinned sources, `1e16219ba9` and the new extension over 11 rounds of 15,000 operations. All returned snapshots matched.

| Case | Pinned PHP | Previous extension | Direct arguments | Rounds ahead of PHP |
| --- | ---: | ---: | ---: | ---: |
| `requestEmpty` | 1,086.2 | 1,010.1 | 982.7 | 10/11 |
| `requestServer` | 2,148.2 | 1,471.7 | 1,429.9 | 11/11 |
| `createRoot` | 2,800.1 | 2,155.9 | 2,113.1 | 11/11 |
| `createAbsolute` | 3,467.9 | 2,592.1 | 2,519.9 | 11/11 |
| `createPost` | 3,162.6 | 2,540.2 | 2,466.3 | 11/11 |
| `createMany` | 8,903.8 | 4,709.2 | 4,684.1 | 11/11 |
| `createAuth` | 3,873.6 | 2,943.1 | 2,958.7 | 11/11 |
| `createGetParams` | 2,931.7 | 2,572.6 | 2,510.4 | 11/11 |
| `createGetMerge` | 3,286.1 | 3,035.8 | 2,979.9 | 11/11 |
| `createPort` | 3,518.4 | 2,720.8 | 2,679.0 | 11/11 |
| `createFragment` | 3,434.1 | 2,585.4 | 2,536.5 | 11/11 |
| `createIpv6` | 3,168.1 | 2,386.3 | 2,346.4 | 11/11 |
| `createNetwork` | 3,111.4 | 2,320.4 | 2,271.8 | 11/11 |
| `createPatch` | 2,825.7 | 2,215.6 | 2,178.7 | 11/11 |
| `createQuery` | 3,453.2 | 2,669.6 | 2,615.8 | 11/11 |
| `createPortRoot` | 3,282.8 | 2,489.9 | 2,447.1 | 11/11 |
| `createEncoded` | 3,142.1 | 2,540.7 | 2,469.2 | 11/11 |

The extension had lower medians than pinned PHP in 27 of 28 creation and header cases. It improved on the previous extension in 16 of 17 request construction cases. Cases without a measured gain over PHP include `inputInitial`. Cases without a gain over the previous extension include `createAuth`.

The strict run with `--request-creation --request-locales --request-render --request-negotiation --request-methods --request-body` measured lower extension medians in 167 of 170 cases over seven rounds of 10,000 calls, including 15 of 15 locale cases. The command returned status 1. The cases without a measured gain were `virtual expression`, `inputInitial`, `routeFormatCached`.


Host load varied during these runs. Treat small differences as inconclusive. The separate check below used 11 alternating rounds of 20,000 calls. The final two columns measure process CPU time with `getrusage()`. The previous timings remain in the wall-clock results above.

| Case | PHP elapsed ns | Extension elapsed ns | PHP CPU ns | Extension CPU ns |
| --- | ---: | ---: | ---: | ---: |
| `requestEmpty` | 1,140.5 | 1,031.1 | 1,139.7 | 1,031.5 |
| `requestServer` | 2,329.4 | 1,558.8 | 2,327.0 | 1,558.9 |
| `routeFormatNew` | 1,238.9 | 1,124.6 | 1,239.0 | 1,124.7 |
| `safeNewPlain` | 1,351.5 | 1,172.3 | 1,351.5 | 1,172.3 |
| `localeNew` | 1,270.1 | 1,139.8 | 1,269.5 | 1,139.9 |
| `localeNewExplicit` | 1,400.3 | 1,212.3 | 1,400.4 | 1,212.4 |

### Preparation checks

The 15 additional cases make 68 assertions per backend, covering raw bytes, repeated initialization, factory replacement, partial construction, re-entry and cyclic references. A temporary build swapping the first two bags and changing the HTTPS port failed nine cases. Both CLI OPcache settings matched pinned PHP for 24,000 generated requests. Separate processes checked autoload failure and retry, sensitive arguments, PCRE state and a factory change while a fiber was suspended in input decoding.

All 8,825 protected files remained unchanged. The two backends matched on 2,425 HttpFoundation tests with 4,657 assertions and 14 inventoried skips and on 2,541 supplemental tests with 9,653 assertions. EventDispatcher, DependencyInjection, HttpKernel and repeated CLI and FPM requests matched with normal and authoritative autoloading where applicable. Reflection matched 165 public or protected methods across eight classes. The PHPStan comparison on 74 source files found no additional diagnostics.

### Preparation measurements

The strict comparison kept all 138 scenarios, with seven rounds at 10,000 iterations. The extension had lower medians for 120 cases, including 17 of 18 construction and header cases. The following cases still took at least as long as PHP.

`stack empty`, `missing`, `one attribute`, `alternating paths`, `virtual attribute`, `virtual expression`, `target create`, `inputInitial`, `stackParent0`, `stackMain0`, `stackMain32`, `popEmpty`, `stackCreateEmpty`, `limit reset 2`, `limit reset 64`, `map 1`, `virtual 1`, `virtual 2`.

The separate comparison used PHP 8.5.6 on macOS ARM64, CLI OPcache, PHP from `42c5c3beed` and the previous release from `c5322fa823`. Each of 11 alternating rounds used fresh processes and compared the resulting values. Times below are median nanoseconds per operation for 10,000 calls per round, or 2,000 calls for the three 37-header cases.

| Operation | PHP | Previous extension | Prepared request | Faster rounds against PHP |
| --- | ---: | ---: | ---: | ---: |
| Extract from empty input | 90.2 | 57.5 | 57.4 | 11/11 |
| Extract one header | 147.7 | 117.3 | 119.3 | 11/11 |
| Extract five headers | 508.0 | 215.1 | 220.3 | 11/11 |
| Extract 37 headers | 2,116.7 | 859.3 | 862.0 | 11/11 |
| Extract with Basic auth | 723.2 | 414.9 | 425.6 | 11/11 |
| Empty HeaderBag | 75.7 | 74.1 | 73.9 | 8/11 |
| HeaderBag with one header | 180.0 | 161.6 | 161.1 | 11/11 |
| HeaderBag with five headers | 587.3 | 290.0 | 288.8 | 11/11 |
| HeaderBag with 37 headers | 4,102.7 | 1,306.2 | 1,279.7 | 11/11 |
| Empty FileBag | 118.8 | 91.5 | 91.4 | 11/11 |
| InputBag with one value | 80.6 | 80.8 | 80.6 | 8/11 |
| Empty Request | 1,034.4 | 2,026.7 | 1,024.4 | 10/11 |
| Request with server parameters | 2,038.8 | 2,514.8 | 1,454.8 | 11/11 |
| Create root path | 2,605.7 | 5,739.7 | 2,023.0 | 11/11 |
| Create absolute URL and query | 3,238.4 | 7,544.6 | 2,383.1 | 11/11 |
| Create POST | 2,988.7 | 6,393.4 | 2,286.1 | 11/11 |
| Create with 37 headers | 8,326.7 | 8,132.5 | 4,393.9 | 11/11 |
| Create with credentials | 3,638.5 | 8,132.0 | 2,696.6 | 11/11 |

A separate probe found that merging GET parameters, explicit ports, fragments, bracketed IPv6 and network paths exceeded PHP time at this stage. The [URL and query comparison](#request-urls-and-query-replacement) measures the subsequent change.

## Request URLs and query replacement

Rust now handles explicit decimal ports, network paths, ordinary IPv4 and bracketed IPv6 addresses. Network paths inherit the supplied transport and port unless the URL specifies a port. A written port remains in `HTTP_HOST`, even at the scheme default. The unmodified host stays in `SERVER_NAME`. The parser checks control bytes before dropping the fragment.

Paths with a colon and no scheme retain Zend URL parsing. On PHP 8.5.6, `//example.test/a:1/b` yields port 1 as well as path `/a:1/b`. PHP also retains ambiguous numeric hosts, scoped or mixed IPv6 literals, unusual ports and malformed inputs.

For methods that put parameters in the query, Rust selects replacement and reconstruction. PHP decodes the original bytes with its own input limits, error suppression and entity handling. Rust invokes Zend's `array_replace` and `http_build_query` on the selected values to preserve numeric keys, references, encoding and nested data. An empty encoded query leaves no question mark. Requests with no replacement parameters retain their original raw query.

The extension shares the synchronous call helpers with request matchers and PCRE. Each call owns its argument slots on the stack, resolves the handler in the current request and checks for exceptions immediately. No PHP handler survives in native worker state. The additional decoder argument is optional. A five-argument call still returns null when it needs a decoder.

### URL and query checks

The new suite adds 13 tests and 60 assertions per backend. A temporary build overriding the port and reversing query precedence failed eight cases. A separate set of 58,968 combinations of authority, path, port and credentials exposed five differences on network paths containing a colon. The new regression case failed against the earlier build. All 58,968 combinations matched after the guard. Both CLI OPcache settings also matched pinned PHP across 48,000 generated requests, including errors and warnings. Separate processes checked recursive parameters, references, enums, object collection, resources, exceptions and changes to the factory during fiber suspension.

The complete HttpFoundation suite matched in both backends with 2,425 tests, 4,657 assertions and 14 inventoried skips. The supplemental suite matched on 2,554 tests and 9,713 assertions. EventDispatcher, DependencyInjection and HttpKernel retained their previous results. Normal and authoritative Composer runs matched for CLI and FPM. All 8,825 protected files stayed unchanged and the PHPStan comparison on 74 source files found no additional diagnostics.

### URL and query measurements

The strict comparison now includes ten more scenarios. All 138 previous workloads remain, with 122 lower extension medians among them. The extension measured lower medians for 10 of the ten additions and 28 of all 28 request creation cases. Across seven rounds at 10,000 iterations, 132 of 148 medians were lower than PHP. The strict comparison exits with status 1. These cases matched or exceeded PHP time.

`stack empty`, `one attribute`, `virtual attribute`, `virtual expression`, `target create`, `stackMain0`, `stackMain32`, `popEmpty`, `stackCreateEmpty`, `limit reset 1`, `limit reset 2`, `limit reset 4`, `limit reset 64`, `map 1`, `virtual 1`, `virtual 2`.

The separate comparison used PHP 8.5.6 on macOS ARM64, CLI OPcache and release builds in alternating fresh processes. Values are median nanoseconds per operation across eleven rounds of 10,000 calls. The reference is `42c5c3beed` and the previous extension is `92a5abca9f`. Each round compared the returned values.

| Operation | PHP | Previous extension | Current extension | Faster rounds against PHP |
| --- | ---: | ---: | ---: | ---: |
| GET parameters | 2,743.8 | 4,475.6 | 2,360.4 | 11/11 |
| Merge GET parameters | 3,081.5 | 5,074.1 | 2,800.1 | 11/11 |
| URL with port | 3,311.7 | 6,256.2 | 2,528.5 | 11/11 |
| URL with fragment | 3,240.1 | 5,907.5 | 2,416.9 | 11/11 |
| Bracketed IPv6 | 2,959.5 | 5,428.9 | 2,259.0 | 11/11 |
| Network path | 2,893.7 | 5,271.7 | 2,184.9 | 11/11 |
| PATCH | 2,625.7 | 2,018.0 | 2,089.2 | 11/11 |
| URL with query only | 3,229.6 | 2,427.0 | 2,493.9 | 11/11 |
| Explicit HTTPS port and no path | 3,065.1 | 5,876.7 | 2,317.8 | 11/11 |
| Encoded bytes | 2,929.6 | 2,296.6 | 2,356.7 | 11/11 |

Compared with the previous extension, PATCH, the query-only URL and the encoded path took 60 to 71 ns longer per call. All ten new cases were faster than pinned PHP in each paired round. A separate repeat of the original 18 cases measured 17 lower extension medians. One-value InputBag construction moved from a small lead in the strict run to 80.8 ns against 80.7 ns for PHP. Both use the same PHP constructor. This difference is too small to establish a gain.

The performance gate remains open for HttpFoundation.

## Request and response header lookups

For initialized `HeaderBag` and `ResponseHeaderBag` instances, Rust normalizes ASCII uppercase and underscores into a 128-byte scratch buffer or a temporary vector for longer names. Zend resolves the resulting bytes using the same numeric key rules as a PHP array. The bridge verifies the declaring class, slots and hooks before borrowing a live map. It caches the verified property offsets for one request. It keeps no header names, values, objects or array pointers across lookups.

`get()` applies its default to a missing header or an empty list. A null first value remains null. `has()` recognizes an empty list, and `contains()` compares strings strictly. Dense lists use the same borrowed slice as HeaderUtils. The first implementation walked a general iterator even for packed inputs. In short alternating runs the strict miss dropped from 126.3 ns to 69.0 ns after using the packed slice.

Response `Set-Cookie` lookups keep the existing cookie conversion. Full response reads and `has()` serialize all cookies, even when looking for an unrelated field. A cookie may throw or change the bag while being converted. Subclasses, lazy objects, uninitialized properties and sparse index-zero diagnostics retain the scoped PHP calls.

Seven additional cases in `rust/tests/HeaderLookupTest.php` pass with 181 assertions in each backend. Removing underscore conversion from a disposable build failed three cases. A separate local comparison matched 16,384 sequences against pinned PHP in CLI with OPcache off and on and in a single FPM worker per backend. Another 64 requests alternated property layouts in one worker. Both startup loading and temporary loading through `dl()` exercised the shared Zend wrappers.

### Header lookup timings

Local medians in ns per operation on macOS ARM64 with PHP 8.5.6, CLI OPcache and a release build. Eleven rounds of 100,000 calls alternated process order. The previous extension is `038c6c4566`. Each case checks its return value, including exact header order for the full map. These response timings use a fixed date and an empty cookie map. Cookie rendering is outside the measured workload.

| Operation | Pinned PHP | Previous extension | Current extension | Faster pairs vs PHP |
| --- | ---: | ---: | ---: | ---: |
| Content-Type | 111.8 | 453.6 | 68.9 | 11/11 |
| Lowercase name | 99.9 | 451.2 | 66.0 | 11/11 |
| Missing with default | 102.6 | 414.9 | 62.2 | 11/11 |
| Stored null | 108.2 | 436.2 | 67.5 | 11/11 |
| Empty list | 107.0 | 421.0 | 68.4 | 11/11 |
| Numeric name | 99.6 | 444.7 | 64.8 | 11/11 |
| Binary name | 107.2 | 450.6 | 65.7 | 11/11 |
| 292-byte name | 396.7 | 655.6 | 265.8 | 11/11 |
| List by name | 101.0 | 298.9 | 80.8 | 11/11 |
| Missing list | 81.8 | 278.0 | 64.1 | 11/11 |
| Present empty list | 102.5 | 179.1 | 62.1 | 11/11 |
| Absent name | 92.2 | 171.2 | 57.9 | 11/11 |
| Match second value | 113.1 | 469.7 | 71.1 | 11/11 |
| Strict miss | 113.0 | 488.8 | 68.6 | 11/11 |
| Response value | 146.9 | 229.2 | 68.9 | 11/11 |
| Response default | 138.7 | 194.8 | 62.4 | 11/11 |
| Response list | 129.6 | 85.0 | 79.0 | 11/11 |
| Full response map | 263.4 | 953.9 | 212.1 | 11/11 |
| Response key present | 161.3 | 948.9 | 60.4 | 11/11 |
| Response key absent | 156.9 | 935.3 | 58.9 | 11/11 |
| Response membership | 146.2 | 249.2 | 71.0 | 11/11 |
| Two alternating response keys | 307.9 | 656.4 | 141.5 | 11/11 |

The extension improved on the previous build in 22 of 22 cases and beat pinned PHP in 22 of 22. In the broader seven-round run at 10,000 calls, 175 of 201 cases had lower extension medians, including 22 of these new lookups. The performance gate remains open.

A separate CLI probe reused a request for the eleven parameter, server and input reads below plus five header operations. It checked the host, read two fields, tested membership and fetched a missing validator. Across nine alternating rounds of 100,000 iterations, the median with OPcache was 874.8 ns for the extension and 1,270.4 ns for pinned PHP. With OPcache disabled the medians were 1,491.6 ns and 1,486.6 ns respectively. With OPcache enabled under private FPM, the same sixteen reads took 852.5 ns for the extension and 1,241.2 ns for pinned PHP. Each of six alternating process pairs ran a warmup request followed by nine timed requests of 20,000 iterations each. The extension had a lower median in each pair. The timings cover only the sixteen reads on a prepared request and exclude network overhead, request construction, routing and response rendering.

## Parameter and input bag reads

### Native parameter methods

At ordinary startup the extension supplies `ParameterBag::get()`, `has()`, `all()` and `InputBag::get()` through internal traits. During preload the PHP trait checks [array reads](#preloaded-parameter-arrays) directly. Other preloaded reads use private readers in their declaring classes. Without the extension, the traits read the map directly for scalar lookups, membership checks and full maps. Keyed array reads and non-scalar input defaults still use the declaring class to preserve namespaced function resolution in diagnostics. Reflection exposes the trait and the origin of each method. Source locations, method order, doc comment indentation and private frames may differ.

Zend coerces a key before selecting the live property, so a `Stringable` key can replace the map. Only a call that already dispatched to a bag method can use the inherited slot. External helpers continue to respect overrides. The request cache retains class metadata and never stores a bag or a parameter value. Hooks, lazy objects and unset properties go through the private reader. An observed call uses the scoped path too.

[Rust](src/http_foundation/parameter_bag.rs) borrows the selected element or the entire map until Zend copies it. For `all($key)`, null and missing entries select an empty array. A different type takes the scoped path for the original exception. [Input reads](src/http_foundation/input_bag.rs) check the default first. A failing weak conversion of a `Stringable` return still reports `InputBag::get()` and preserves the previous exception.

The [six additional tests](tests/ParameterBagMethodsTest.php) passed with 44 assertions on pinned PHP, current PHP and the extension. The [JIT probe](integration/parameter-methods.php) checks reflected parameter strings, references and 4,096 replacements in each preload mode. Returning the full map for an explicitly null key in a disposable build failed both checks. Locally, 228 public and protected signatures across 13 classes agreed. In each of three CLI configurations, 3,444 weak and 3,372 strict call outcomes and diagnostics agreed. Across 64 requests per mode, each FPM worker processed 16,384 sequences with preloading and 16,384 without it.

#### PHP fallback timings

On macOS ARM64 with PHP 8.5.6 and CLI OPcache, we rotated the execution order of four configurations over 12 rounds of 150,000 calls per case in `parameter-methods.php` and `bag-reads.php`. The PHP fallback had lower medians in 26 of 28 cases compared with `aeac4bbe0c`. The table includes both slower cases. In the same run the unchanged release extension had lower medians than pinned Symfony PHP in all 28 cases.

| Case | PHP at `aeac4bbe0c` (ns) | Direct PHP reads (ns) |
| --- | ---: | ---: |
| `parameterValue` | 94.0 | 69.2 |
| `inputValue` | 161.4 | 108.7 |
| `inputString` | 214.0 | 139.1 |
| `inputArray` | 91.8 | 93.8 |
| `inputMissingArray` | 94.5 | 96.7 |

#### Direct method timings

Local medians in nanoseconds per operation on macOS ARM64, PHP 8.5.6, CLI OPcache and release builds. The comparison alternated process order across 11 rounds of 40,000 calls using pinned PHP, the previous extension `4b72d8cae6` with its corresponding PHP classes and the current build. The last column counts individual rounds.

| Case | Pinned PHP | Previous Rust | Current Rust | Faster than PHP |
| --- | ---: | ---: | ---: | ---: |
| `parameterValue` | 58.9 | 59.7 | 42.5 | 11/11 |
| `parameterDefault` | 55.4 | 65.4 | 49.3 | 11/11 |
| `parameterNull` | 56.1 | 58.7 | 42.7 | 11/11 |
| `parameterMap` | 45.0 | 51.8 | 37.2 | 11/11 |
| `parameterPresentNull` | 46.4 | 54.3 | 43.1 | 11/11 |
| `serverPresent` | 46.8 | 54.3 | 42.9 | 10/11 |
| `inheritedBagGet` | 58.4 | 281.0 | 43.4 | 11/11 |
| `inheritedBagHas` | 48.5 | 186.3 | 45.5 | 11/11 |
| `inheritedBagAll` | 58.0 | 278.2 | 42.3 | 11/11 |
| `inputValue` | 92.9 | 63.3 | 42.8 | 11/11 |
| `inputNull` | 86.2 | 61.7 | 43.0 | 11/11 |
| `inputMap` | 45.6 | 53.3 | 38.0 | 11/11 |
| `inputMissingArray` | 61.0 | 58.8 | 45.9 | 11/11 |
| `inputString` | 118.8 | 63.0 | 63.6 | 11/11 |
| `inputCast` | 132.7 | 76.3 | 77.8 | 11/11 |

The current build had lower medians than pinned PHP in 28 of 28 bag reads and lower medians than the previous build in 26 of 28. The previous build was faster on `inputString` and `inputCast`. Both used the same `InputBag::getString()` implementation at that point. The [follow-up](#string-input-reads) measures that path separately. The full five-round run at 3,000 operations retained all 563 earlier cases and added [ten cases](benchmarks/parameter-methods.php). It recorded 557 lower medians across 573 cases. The strict performance check remains open.

```sh
python3 rust/tools/benchmark-http-foundation.py --bag-reads --parameter-methods --rounds 11 --iterations 40000
```

### Temporary values from parameter hooks

With `zend.exception_ignore_args=0`, throwing from the invalid-value callback retained its argument as long as the application kept the exception. The Rust reader now invokes scoped closures with stack arguments. When a lookup returns an invalid value, the PHP callback assigns it to a local variable and returns. The declaring method then creates the original exception. An [independent test](tests/ParameterBagLifetimeTest.php) checks a single property read, the diagnostic and collection of the temporary object while the exception is still alive.

The table reports median nanoseconds per call over 15 rounds on macOS ARM64 with PHP 8.5.6 NTS, CLI OPcache and exception arguments enabled. Each round rotated five processes, including both branch PHP controls. Each operation ran 100 warmup calls and 15,000 timed calls. The exception cases include the catch and message read.

| Operation | Pinned PHP | Rust at `aaf54eb617` | Updated Rust | Branch PHP |
| --- | ---: | ---: | ---: | ---: |
| Stored array | 55.6 | 40.6 | 40.7 | 80.9 |
| Array from a hook | 119.7 | 363.9 | 354.9 | 146.5 |
| Missing key on a hook | 120.2 | 364.1 | 357.0 | 147.4 |
| Invalid stored value | 356.9 | 1,365.1 | 725.9 | 448.0 |
| Invalid temporary value | 429.1 | 1,404.4 | 787.2 | 515.9 |

Invalid values took less time than in the preceding extension. The [public call report](PERFORMANCE.md#foundation-calls) tracks both a successful hook and a rejected value.

[Rust](src/http_foundation/parameter_bag/hooks.rs) now calls the hook itself and creates the exception of an invalid value, with the file and the line of the original `throw`. It no longer enters `readArrayScoped()`. Lazy objects, uninitialized properties and magic getters keep that method. Instructions per call:

| Operation | Pinned PHP | Before | Now | Now, no extension |
| --- | ---: | ---: | ---: | ---: |
| Stored array | 833 | 602 | 649 | 1,099 |
| Invalid stored value | 6,218 | 7,751 | 5,537 | 7,553 |
| Array from a hook | 1,905 | 2,511 | 1,745 | 2,208 |
| Missing key on a hook | 1,914 | 2,480 | 1,827 | 2,212 |
| Invalid value from a hook | 7,472 | 8,857 | 8,258 | 8,732 |
| `all()` on a hook | 1,429 | 2,086 | 1,660 | 1,473 |
| `get()` on a hook | 2,463 | 3,369 | 3,182 | 2,125 |
| `has()` on a hook | 1,479 | 2,218 | 1,822 | 1,508 |

The last four remain slower with the extension: PHP runs a hook from PHP code without a new executor, which an internal method cannot do. Without the extension, `all()` with a key still takes 250 to 350 more instructions than in pinned PHP for a valid value: it calls `readArrayScoped()`, and reading the map in the trait instead repeats known taint reports of Psalm. The [tests](tests/ParameterBagHookReadTest.php) run on both backends. A comparison of 165,000 random bags and file bags found no difference with the extension.

### String input reads

`InputBag::getString()` uses the same [Rust scalar lookup](src/http_foundation/input_bag.rs) as `get()`. Zend validates and coerces both arguments before reading the property. Converting the default may change the map or throw even if the requested key was present. A missing key selects the supplied default or an empty string. A stored null always casts to the empty string.

Zend copies the selected value before converting it. This keeps the value alive if a warning handler replaces the map during a NaN cast. Objects, invalid inputs and uninitialized properties use the scoped conversion, including the native `symfony_rust_input_string` frame for `Stringable` objects. PHP and preloaded classes retain a public wrapper with the same signature.

The [five added tests](tests/InputStringMethodsTest.php) passed with 23 assertions in each backend. CI verifies both arguments in strict mode and runs the [JIT probe](integration/input-string.php) with and without preloading. Changing the native implicit default to true in a disposable build failed the new PHPUnit and CLI checks. Locally, 364 weak and 352 strict outcomes and diagnostics agreed in each of three CLI configurations. A single worker per mode and backend processed 16,384 FPM sequences with preloading and 16,384 without it.

Local medians in nanoseconds per operation on macOS ARM64 with PHP 8.5.6 and CLI OPcache. The previous release build and matching PHP classes came from `27fa24e18f`. Eleven rounds of 40,000 calls alternated process order. The first two cases are part of `--bag-reads`. The remaining four extend the local comparison with missing keys, stored nulls, booleans and binary strings.

| Case | Pinned PHP | Previous Rust | Current Rust | Faster than PHP |
| --- | ---: | ---: | ---: | ---: |
| `inputString` | 118.9 | 63.4 | 43.1 | 11/11 |
| `inputCast` | 131.9 | 77.7 | 57.7 | 11/11 |
| `inputMissingString` | 114.7 | 64.2 | 44.1 | 11/11 |
| `inputNullString` | 112.7 | 65.7 | 46.4 | 11/11 |
| `inputFalseString` | 119.1 | 64.5 | 45.0 | 11/11 |
| `inputBinaryString` | 117.4 | 62.7 | 42.3 | 11/11 |

The current build had lower medians than both pinned PHP and the previous build in all six string cases. The separate five-round run at 3,000 operations recorded 560 lower medians across the same 573 cases. The strict performance check remains open.

A separate conversion check compared 27,264 combinations against the pinned sources with OPcache off, on and under the tracing JIT. On local PHP 8.5.6, the reference exceeded the timeout when a handler threw while coercing a NaN default. This prevented a reference comparison for another 384 combinations. The current PHP and extension paths both propagated that exception and matched across all 27,648 combinations. The upstream suite and the benchmark inventory are unchanged.

### Preloaded parameter arrays

During OPcache preload the public [PHP trait](../src/Symfony/Component/HttpFoundation/Internal/ParameterBagMethods.php) now calls the [Rust array reader](src/http_foundation/parameter_bag.rs) before entering the private fallback. Empty and missing keys keep their distinct semantics. The scoped method still handles property hooks, invalid values and exceptions. Ordinary extension startup uses the internal trait as before. The release binary was identical to `6e95fb3251`.

[Ten form cases](tests/RequestFormCloneTest.php) make 66 assertions about payload copies, nested references, lazy bags, streams and object lifetimes. An isolated adapter that passed null for every key failed two original cases and four existing supplemental cases. PHP 8.5.14 debug passed the 664 original ParameterBag, InputBag and Request cases and 118 supplemental cases on both backends with and without preload. PHP 8.5.6 on macOS arm64 passed 3,542 supplemental cases with 25,024 assertions per backend, including the new form cases.

The pinned PHP sources, current PHP adapters and native build agreed on 23,104 bag reads in each standard CLI and FPM mode. Each FPM worker served 64 requests with 128 object lifetime checks. A separate tracing JIT run changed 16 reads on a hooked subclass in both PHP runs without the extension. The previous and current native builds matched PHP without JIT on every read. With tracing JIT forced on, the native build passed 1,702 HTTP cases. Both PHP runs without the extension reproduced two failures in the existing server and header bag property hook checks.

Median nanoseconds per operation on macOS arm64 with PHP 8.5.6 follow. Each comparison alternated backend order. A local form probe timed `getPayload()->all()` for six inputs over 19 rounds of 24,500 iterations. The [body benchmark](benchmarks/request-body.php) ran 11 rounds of 8,000 and the [bag benchmark](benchmarks/bag-reads.php) ran 21 rounds of 41,000. The previous build is `6e95fb3251`.

| Operation | PHP | Previous | Native | PHP preload | Previous preload | Native preload |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `readFormField` | 111.1 | 92.2 | 92.0 | 109.7 | 125.6 | 108.0 |
| `readFormNull` | 110.0 | 93.3 | 92.1 | 109.9 | 125.1 | 108.3 |
| `readFormNested` | 110.6 | 91.5 | 93.2 | 110.1 | 124.4 | 107.7 |
| `readFormList` | 111.2 | 92.6 | 93.1 | 111.3 | 128.0 | 107.4 |
| `readFormLarge` | 120.3 | 100.0 | 100.1 | 119.4 | 133.4 | 115.7 |
| `readFormStream` | 110.8 | 92.1 | 92.1 | 110.2 | 124.4 | 108.0 |
| `bodyForm` | 124.5 | 103.3 | 105.3 | 123.0 | 137.5 | 118.5 |
| `bodyPayload` | 369.6 | 207.0 | 205.4 | 384.9 | 257.5 | 239.1 |
| `inputMap` | 46.6 | 39.0 | 39.6 | 47.2 | 72.3 | 58.7 |
| `parameterArray` | 60.1 | 43.2 | 44.5 | 61.9 | 75.1 | 61.0 |
| `inputArray` | 60.6 | 43.2 | 44.5 | 60.1 | 75.5 | 58.4 |
| `inputMissingArray` | 62.3 | 47.5 | 47.0 | 64.7 | 79.6 | 60.8 |

The 12 form and 25 body cases improved over PHP in both modes. All six preloaded form reads improved over the previous adapter. The ordinary startup comparison recorded lower native medians on all 18 bag reads. Preloading Request alone or together with the bag classes recorded 11 gains in 18 cases. The higher medians were `parameterValue`, `parameterDefault`, `parameterNull`, `parameterReference`, `serverValue`, `serverPresent`, `inputMap`. The isolated `inputMap` read improved from 72.3 ns to 58.7 ns with preload. PHP measured 47.2 ns.

The full local comparison recorded 730 gains in 731 HTTP cases, 324 in 327 Routing cases, 22 in 23 dispatch cases and all four controller cases. The higher medians were `cloneSharedInput`, `match page`, `prefix trace 8`, `expression trace wide` and `empty`. All five improved over PHP in separate repeats. The 17-round matcher repeat recorded 31 gains in 34 cases with OPcache and all 34 with preload. Its higher medians without preload were `prefix trace 1`, `expression trace 1`, `expression match 64`.

The [Linux comparison at 6e95fb3251](https://github.com/taciclei/symfony/actions/runs/50599363357/job/156130783124) recorded gains on all 327 Routing, all 23 dispatch and 729 of 731 HTTP cases. The higher medians were `virtual expression`, `statusBinaryOk`. In the 17-round local repeat the binary status check improved on PHP, while `virtual attribute`, `virtual expression` took longer. In a 23-round repeat, the virtual expression check took 262.0 ns against 260.0 ns in PHP. The performance gate remains open.

### Scoped bag readers

The extension reads initialized `ParameterBag`, `ServerBag` and `InputBag` maps without creating closures. Zend checks the declaring class, protected slot, hooks and layout. Its request-local cache holds class metadata only. Every operation reads the live slot, including changes made through aliases. Zend resolves integer and binary keys and copies the selected value with its original reference-counting flags. This also preserves immutable empty arrays.

Rust distinguishes an absent key from a stored null for `get()` and `has()`. Both states coalesce to an empty array in `all($key)`. Scalar inputs go directly to the existing PHP return type or string cast. A returned bag signals the scoped path for `get()`, including a stored reference to the bag itself. Lazy objects, uninitialized or hooked properties, non-scalar defaults, `Stringable` objects and errors retain the observable PHP calls. The default is checked before a lazy object can initialize.

The seven new cases in `rust/tests/BagReadTest.php` pass with 99 assertions in each mode. Replacing a stored null with the default in a disposable build failed two cases. A separate local comparison matched 16,384 sequences against pinned PHP in CLI with OPcache off and on and across 64 requests in a single FPM worker per backend. Another 64 requests alternated compatible and incompatible property layouts.

### Lookup timings

Local medians in ns per call on macOS ARM64 with PHP 8.5.6, CLI OPcache and a release build. Eleven rounds of 100,000 calls per case alternated process order. The previous extension is `8db9c2f753`. The last column counts pairs in which the current extension beat pinned PHP.

| Operation | Pinned PHP | Previous extension | Current extension | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| Parameter value | 55.7 | 251.2 | 54.9 | 9/11 |
| Parameter default | 51.9 | 180.8 | 60.0 | 0/11 |
| Stored null | 52.7 | 248.1 | 54.4 | 1/11 |
| Reference | 54.3 | 251.4 | 54.3 | 3/11 |
| Nested parameters | 55.4 | 264.5 | 51.7 | 11/11 |
| Server value | 52.8 | 258.2 | 54.1 | 1/11 |
| Server key present | 43.8 | 179.3 | 49.9 | 0/11 |
| Input value | 87.2 | 537.1 | 57.7 | 11/11 |
| Input default | 87.6 | 460.2 | 59.7 | 11/11 |
| Null input | 81.5 | 534.0 | 56.8 | 11/11 |
| Numeric key | 87.7 | 530.9 | 57.4 | 11/11 |
| Leading zero | 88.6 | 537.5 | 58.6 | 11/11 |
| Binary key | 85.7 | 532.8 | 56.8 | 11/11 |
| Input string | 111.6 | 811.4 | 57.4 | 11/11 |
| Integer to string | 124.4 | 829.6 | 70.3 | 11/11 |
| Full input map | 43.2 | 268.2 | 49.8 | 0/11 |
| Nested input | 55.5 | 264.8 | 51.9 | 11/11 |
| Missing nested input | 57.8 | 268.2 | 55.3 | 11/11 |

The extension improved on the previous build in 18 of 18 cases and beat pinned PHP in 13 of 18. The remaining cases were `parameterDefault`, `parameterNull`, `serverValue`, `serverPresent`, `inputMap`. The broader seven-round run at 10,000 calls kept all 161 previous cases and added these 18. It recorded lower medians in 153 of 179 cases, including 13 of the new ones. The strict performance check remains open.

A separate local CLI probe reused a request for eleven reads per iteration. It fetched four attributes, checked and read server parameters, and made five query lookups including a missing sort order and a nested filter. Across nine alternating rounds of 100,000 iterations, the median with OPcache was 574.1 ns for the extension and 726.2 ns for pinned PHP. With OPcache disabled the medians were 984.8 ns for the extension and 921.4 ns for pinned PHP. These timings cover the lookups on an existing request. They exclude request construction, routing and response rendering.

## Native session methods

The [request trait](../src/Symfony/Component/HttpFoundation/Internal/RequestSessionMethods.php) and the [stack trait](../src/Symfony/Component/HttpFoundation/Internal/RequestStackMethods.php) provide the PHP implementations of `Request::hasSession()`, `Request::getSession()` and `RequestStack::getSession()`. Rebuild the extension with the matching checkout. The normal extension registers internal methods. The [preloaded methods](#preloaded-session-methods) share Rust selection with the internal methods. Reflection reports different method origins and source locations.

[Rust](src/http_foundation/request/state.rs) classifies the live session slot. Presence checks leave factories untouched, including when a caller names the initialization flag. A ready object can be returned directly. For a deferred stack read, Rust selects the request at the signed current index. Zend retains that receiver during the call even if the factory pops it. Missing requests and missing sessions use the original exception constructor and preserve the distinct messages on the stack and the request.

The [Zend bridge](src/zend_bridge.c) checks the property owner, union type, hooks and lazy state. Plain inherited readers can share the verified offset after PHP dispatch. Stack reads still call overrides on subclasses. A hooked property keeps both reads in the initialization check. The cache holds class, method and offset metadata only for the current PHP request.

A factory can suspend or replace the session. Zend copies a returned reference by value before releasing the factory because its destructor may write through that reference. The exact Request setter is a typed assignment. Zend can perform it directly for an instance of the session interface when the live slot still contains a shared closure. References, invalid results, overrides and any release that could run a destructor keep the PHP setter.

### Session exception construction and inherited factories

On a missing session, the [Zend bridge](src/zend_bridge.c) autoloads the exception inside `getSession()`. A failed autoload can be retried. Each miss creates a fresh exception using the real PHP constructor with one argument on Request and none on RequestStack. Only the exact class with three optional parameters uses the direct Zend call frame. Other signatures and aliases use ordinary Zend calls or the scoped PHP method. Constructor failure preserves the pending exception. Preloaded [Request](../src/Symfony/Component/HttpFoundation/Internal/RequestSessionMethods.php) and [RequestStack](../src/Symfony/Component/HttpFoundation/Internal/RequestStackMethods.php) throw from their PHP readers.

[Rust](src/http_foundation/request/state.rs) asks Zend about the setter only for deferred factories on subclasses. Each inherited property must match the declaring class's slot. This avoids repeating the full layout lookup when subclasses alternate. Redeclared properties, hooks and overridden setters retain their scoped PHP behavior. Class and method metadata expire at request shutdown. PHP owns the factory and session throughout suspension and reentry.

[Four additional tests](tests/RequestSessionCallTest.php) cover the public exception trace, inherited factories returning by reference, suspended factories and property hooks. Two tests failed on the previous build. The [JIT probe](integration/session-constructor.php) checks autoload failure, retry and the constructor caller for each reader before and after preload. Local comparisons also covered eight constructor variants, 336,000 stack operations and 16,384 session sequences per CLI configuration. Each FPM mode matched on 16,384 sequences. In a separate run forcing tracing JIT across the entire focused suite, the extension passed all 1,670 tests. PHP alone reproduced the ServerBag and HeaderBag hook count failures on the pinned sources.

The [factory](benchmarks/session-factories.php), [dispatch](benchmarks/session-dispatch.php), [method](benchmarks/session-methods.php) and [request](benchmarks/request-sessions.php) workloads ran in 13 alternating rounds of 30,000 operations on macOS arm64 with PHP 8.5.6 and OPcache. The focused session comparison measured lower medians than pinned PHP on 36 of 36 cases at ordinary startup and 34 of 36 with preload. Cases without a gain under preload were `missingRequestSession`, `emptySessionInitialized`. Compared with the previous build, the new build had 18 lower medians at ordinary startup and 13 under preload. The tables show the three missing-session cases and five new cases in median nanoseconds. The last column counts rounds faster than pinned PHP.

#### Exception and factory costs at ordinary startup

| Case | Pinned PHP | `598d7554d6` | New build | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| `missingRequestSession` | 299.43 | 290.65 | 284.60 | 11/13 |
| `missingStackSession` | 337.83 | 294.80 | 290.55 | 13/13 |
| `missingEmptySession` | 307.83 | 291.50 | 284.90 | 11/13 |
| `factoryInherited` | 151.08 | 634.73 | 123.01 | 13/13 |
| `factoryInheritedReference` | 151.02 | 637.13 | 126.81 | 13/13 |
| `factoryAlternating` | 361.03 | 1343.37 | 268.67 | 13/13 |
| `sessionAlternating` | 114.42 | 112.68 | 59.90 | 13/13 |
| `sessionAlternatingPresence` | 120.31 | 108.78 | 57.30 | 13/13 |

#### Exception and factory costs with OPcache preload

| Case | Pinned PHP | `598d7554d6` | New build | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| `missingRequestSession` | 298.67 | 301.15 | 302.69 | 2/13 |
| `missingStackSession` | 337.92 | 307.19 | 310.41 | 13/13 |
| `missingEmptySession` | 307.65 | 302.03 | 305.45 | 10/13 |
| `factoryInherited` | 150.47 | 653.15 | 136.99 | 13/13 |
| `factoryInheritedReference` | 151.06 | 655.65 | 138.65 | 13/13 |
| `factoryAlternating` | 357.61 | 1370.42 | 280.00 | 13/13 |
| `sessionAlternating` | 114.23 | 135.33 | 84.45 | 13/13 |
| `sessionAlternatingPresence` | 120.68 | 120.65 | 71.46 | 13/13 |

The full macOS comparison measured 726 lower native medians out of 726 in five rounds of 3,000 operations and 726 of 726 in seven rounds of 3,600 operations. Both local runs passed the strict comparison. The cross-platform check remains open.

### Preloaded session methods

The [PHP request](../src/Symfony/Component/HttpFoundation/Internal/RequestSessionMethods.php) and [stack](../src/Symfony/Component/HttpFoundation/Internal/RequestStackMethods.php) traits now call the same [Rust session selection](src/http_foundation/request/state.rs) as the internal methods when OPcache preloads the classes. The [Zend bridge](src/zend_bridge.c) checks the active method and declaring scope, reads the current receiver and uses PHP's converted boolean argument. It caches the method identity for the request, never a closure, receiver or session value. Older extensions keep the scoped PHP implementations.

A subclass with an overridden setter still goes through that method. [Inherited factories](#session-exception-construction-and-inherited-factories) can now use native selection. During a stack read Zend holds the selected request until the virtual call finishes, even if a Fiber suspends and another caller removes the request. When a session is missing, the preloaded method throws in its PHP frame. The internal method runs the real exception constructor and hands each fresh exception to Zend. This preserves the distinct messages, constructor failures and previous exceptions.

[Four additional tests](tests/RequestSessionPreloadTest.php) cover callable receivers, weak and named flags, suspension, chained exceptions and setter overrides. The [tracing JIT probe](integration/session-methods-preload.php) rejects unrelated callers and runs 4,096 iterations per mode. Ignoring the initialization flag in an isolated preloaded build failed both checks. The restored build passed 1,662 focused tests with 9,297 assertions per backend before and after preload. Forcing tracing JIT across that entire group passed with the extension. The PHP runs reproduced the two property hook failures in ServerBag and HeaderBag on the pinned sources as well.

Six local CLI configurations matched the reference on 336,000 stack operations and 16,384 session sequences each. Separate FPM workers matched 16,384 sequences each with and without preload. The PHP 8.5.14 debug build passed 167 selected tests per mode. Local constructor comparisons covered ordinary, inherited, overridden, variadic, deprecated and required arguments with reentry, exceptions and suspension.

The [dispatch](benchmarks/session-dispatch.php), [method](benchmarks/session-methods.php) and [request](benchmarks/request-sessions.php) workloads ran in 13 alternating rounds of 30,000 operations with PHP 8.5.6 and OPcache on macOS arm64. Values are median nanoseconds per operation. The last column counts rounds faster than pinned PHP. The focused session comparison measured lower medians than pinned PHP on 31 of 31 cases at ordinary startup and 28 under preload. The preloaded cases without a gain were `missingRequestSession`, `emptySessionInitialized`, `sessionAbsent`. Against the previous extension the new build recorded 11 lower medians at ordinary startup and 29 with preload. Small differences varied across rounds.

#### Sessions at ordinary startup

| Case | Pinned PHP | `8ca8a56329` | New build | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| `factoryRequest` | 153.88 | 118.97 | 118.58 | 13/13 |
| `factoryStack` | 220.38 | 151.86 | 153.32 | 13/13 |
| `factoryNested` | 223.31 | 153.17 | 154.99 | 13/13 |
| `factoryMatch` | 289.25 | 211.73 | 214.18 | 13/13 |
| `factoryOther` | 287.20 | 213.08 | 213.77 | 13/13 |
| `factoryDeferred` | 84.82 | 52.47 | 54.09 | 13/13 |
| `previousNullCookie` | 184.65 | 121.18 | 122.75 | 12/13 |
| `missingRequestSession` | 311.58 | 301.16 | 303.91 | 8/13 |
| `missingStackSession` | 346.41 | 308.93 | 306.24 | 10/13 |
| `missingEmptySession` | 318.48 | 305.88 | 305.02 | 10/13 |
| `inheritedSessionGet` | 56.43 | 38.47 | 39.93 | 13/13 |
| `inheritedSessionPresent` | 49.26 | 35.28 | 35.44 | 13/13 |
| `inheritedSessionDeferred` | 60.80 | 41.24 | 41.13 | 13/13 |
| `referencedSessionGet` | 57.96 | 38.19 | 40.30 | 13/13 |
| `referencedSessionPresent` | 60.28 | 37.59 | 38.30 | 13/13 |
| `emptySessionInitialized` | 46.80 | 36.63 | 36.82 | 12/13 |
| `namedSessionInitialized` | 63.54 | 40.55 | 41.59 | 13/13 |
| `referencedSessionFactory` | 156.45 | 120.75 | 122.08 | 12/13 |
| `sessionAbsent` | 45.28 | 35.99 | 35.62 | 12/13 |
| `sessionPresent` | 49.72 | 35.53 | 36.17 | 13/13 |
| `sessionLazy` | 49.04 | 35.98 | 35.26 | 13/13 |
| `sessionInitialized` | 59.06 | 37.40 | 37.19 | 12/13 |
| `sessionDeferred` | 56.91 | 38.21 | 37.67 | 11/13 |
| `sessionGet` | 57.47 | 38.72 | 39.78 | 12/13 |
| `sessionMain` | 121.79 | 49.22 | 48.77 | 13/13 |
| `sessionNested` | 119.80 | 48.56 | 49.20 | 13/13 |
| `sessionDeep` | 119.80 | 49.38 | 49.85 | 13/13 |
| `previousAbsent` | 60.07 | 48.46 | 48.35 | 13/13 |
| `previousNoCookie` | 85.07 | 52.39 | 52.73 | 12/13 |
| `previousOther` | 179.24 | 121.94 | 123.87 | 13/13 |
| `previousMatch` | 182.28 | 123.45 | 122.76 | 12/13 |

#### Sessions with OPcache preload

| Case | Pinned PHP | `8ca8a56329` | New build | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| `factoryRequest` | 157.08 | 177.97 | 132.68 | 12/13 |
| `factoryStack` | 224.30 | 251.83 | 188.75 | 12/13 |
| `factoryNested` | 225.30 | 252.01 | 185.97 | 12/13 |
| `factoryMatch` | 289.79 | 318.82 | 269.11 | 13/13 |
| `factoryOther` | 288.69 | 318.45 | 270.49 | 11/13 |
| `factoryDeferred` | 85.73 | 53.54 | 53.77 | 11/13 |
| `previousNullCookie` | 185.38 | 160.24 | 157.82 | 12/13 |
| `missingRequestSession` | 311.12 | 374.87 | 312.31 | 7/13 |
| `missingStackSession` | 356.43 | 378.52 | 318.49 | 11/13 |
| `missingEmptySession` | 322.11 | 375.04 | 314.89 | 12/13 |
| `inheritedSessionGet` | 59.19 | 441.01 | 53.92 | 11/13 |
| `inheritedSessionPresent` | 49.28 | 263.64 | 46.11 | 11/13 |
| `inheritedSessionDeferred` | 62.02 | 465.11 | 51.25 | 11/13 |
| `referencedSessionGet` | 59.38 | 77.64 | 54.08 | 11/13 |
| `referencedSessionPresent` | 60.57 | 70.80 | 48.33 | 12/13 |
| `emptySessionInitialized` | 47.00 | 70.19 | 47.11 | 7/13 |
| `namedSessionInitialized` | 64.74 | 72.70 | 50.82 | 13/13 |
| `referencedSessionFactory` | 158.16 | 179.82 | 135.40 | 12/13 |
| `sessionAbsent` | 46.20 | 69.31 | 46.23 | 5/13 |
| `sessionPresent` | 49.62 | 69.27 | 46.11 | 11/13 |
| `sessionLazy` | 49.14 | 69.00 | 46.20 | 11/13 |
| `sessionInitialized` | 59.84 | 71.32 | 48.74 | 13/13 |
| `sessionDeferred` | 57.69 | 70.64 | 48.84 | 12/13 |
| `sessionGet` | 58.08 | 77.53 | 53.53 | 12/13 |
| `sessionMain` | 122.08 | 95.28 | 64.96 | 12/13 |
| `sessionNested` | 122.07 | 96.42 | 64.67 | 13/13 |
| `sessionDeep` | 122.46 | 95.48 | 64.84 | 13/13 |
| `previousAbsent` | 61.10 | 48.03 | 48.37 | 13/13 |
| `previousNoCookie` | 86.15 | 53.54 | 53.48 | 12/13 |
| `previousOther` | 182.97 | 157.94 | 155.84 | 12/13 |
| `previousMatch` | 184.39 | 159.32 | 157.36 | 12/13 |

The full macOS comparison measured 720 lower native medians out of 721 in five rounds of 3,000 operations and 720 of 721 in seven rounds of 3,600 operations. The first run showed no gain on `inheritedBagHas`. The second run showed no gain on `virtual expression`. The performance check remains open across platforms. A separate comparison of `inheritedBagHas` at 65,000 iterations measured 45.48 ns with the extension and 47.36 ns with pinned PHP, with gains in 12 of 15 rounds. A separate comparison of `virtual expression` at 22,000 iterations measured 251.50 ns with the extension and 253.09 ns with pinned PHP, with gains in 10 of 15 rounds.

### Session method verification

[Six cases](tests/RequestSessionMethodsTest.php) add 37 assertions for named flags, references, hooks, overrides, suspension and reentrant destruction. The destruction test exposed a different returned object when the factory was released before the return value was copied. Ignoring the initialization flag in an isolated build also failed PHPUnit and the [CLI probe](integration/session-methods.php). CI runs 48 session cases before preload and includes the session methods in the focused HTTP tests on each backend.

A local comparison checked 228 public and protected method signatures across 13 classes against pinned PHP. Strict and weak argument probes matched with OPcache off, on and under the tracing JIT. Private FPM workers agreed on 64 requests of 256 session sequences each, repeated with preloading. The exception probe compared 384 constructor invocations per backend with OPcache off and on, including a constructor that throws.

### Session method measurements

Run the [new workloads](benchmarks/session-methods.php) with the earlier request and dispatch cases.

```sh
python3 rust/tools/benchmark-http-foundation.py --request-sessions --session-dispatch --session-methods
```

On macOS arm64 with PHP 8.5.6 and CLI OPcache, a three-way comparison alternated process order over 11 rounds of 15,000 operations. Each operation checked its result. Times are medians in nanoseconds.

| Case | Pinned PHP | Previous extension (13a9795b3f) | Current extension |
| --- | ---: | ---: | ---: |
| `sessionAbsent` | 46.2 | 50.9 | 36.4 |
| `sessionInitialized` | 59.8 | 51.7 | 38.6 |
| `sessionGet` | 58.1 | 59.5 | 39.8 |
| `sessionMain` | 122.0 | 77.8 | 50.6 |
| `inheritedSessionGet` | 58.2 | 396.8 | 38.9 |
| `factoryRequest` | 156.9 | 158.7 | 120.7 |
| `factoryStack` | 224.0 | 215.9 | 154.8 |
| `missingRequestSession` | 309.8 | 315.1 | 303.8 |
| `missingEmptySession` | 321.2 | 317.1 | 305.8 |

The extension recorded a lower median than pinned PHP in 31 of 31 session workloads in the three-way comparison. The separate seven-round run at 10,000 operations measured lower extension medians in 31 of 31 session workloads and 60 of 61 cases including the 30 shared cases.

The full five-round run retained all 573 previous cases and added eight. At 3,000 operations per round, the extension had lower medians in 571 of 581 cases, including 8 of the eight additions. The component performance gate remains open.

The short full run measured 323.0 ns in PHP and 327.8 ns in the extension for an empty stack. In the seven-round run these medians were 322.5 ns and 308.6 ns. Across the 11 longer rounds, all 341 paired session comparisons favored the extension over pinned PHP. Compared with the previous extension, 28 medians improved. `factoryDeferred`, `previousAbsent` and `previousNoCookie` increased by less than one nanosecond each. The runs used a shared machine.

The other full-run cases without a measured gain were `check`, `virtual expression`, `target create`, `inputInitial`, `policyHasMaxAge`, `policyNoDirective`, `policyRevalidate`, `languagesCached` and `limit reset 2`.

## Deferred sessions and request stacks

The [earlier adapter](src/http_foundation/request/state.rs) distinguishes an absent session, a ready object and a deferred factory in one native read. PHP holds the closure only while invoking it, releases the local copy before calling the typed setter and returns the actual factory result. The bridge never returns the protected closure to a caller. The two public getters retain their own exception messages.

The [stack reader](src/http_foundation/request_stack.rs) selects the signed key `count - 1`, including for sparse arrays. For a deferred session, Zend copies the selected request before the factory can remove it or reenter the stack. A ready session can be returned immediately. The request-local cache holds the verified class and private property offset. Each operation reads the live slot. Startup and shutdown both clear the cache. Lazy objects, uninitialized properties, unsupported layouts and overrides retain scoped PHP access.

For an ordinary request, Rust tests session presence before borrowing the cookie map. An empty map leaves the factory untouched. PHP selects the receiver of `has()` before resolving the name, so replacing the bag during a callback preserves the original receiver. A lazy cookie bag still initializes through PHP.

### Verification of deferred sessions

[Eleven additional cases](tests/SessionDispatchTest.php) with 44 assertions exercise missing sessions, nested resolution, retries, exceptions, references, sparse keys, lazy objects and virtual reads. In a separate build, deliberately selecting the wrong stack key, disabling closure detection and reversing the cookie check broke ten cases. Both real backends passed all eleven. [A separate regression case](tests/SessionObjectTest.php) with five assertions covers a valid session object that casts to false. Both getters compare the missing marker strictly. All 120 public and protected methods across four classes matched the pinned signatures.

A differential run compared 16,384 sequences per backend and mode in a persistent FPM worker and in CLI with OPcache off and on. The pinned sources, PHP fallback and extension produced identical digests. Another 64 requests alternated property layouts in one native FPM worker. The 15 kernel cases also matched with both OPcache settings.

### First access timings

The [focused comparison](benchmarks/session-dispatch.php) used PHP 8.5.6 on macOS arm64 with CLI OPcache. Each column gives median nanoseconds per operation across 11 rounds of 28,000 calls. The previous release build used `979e6fc3e8`. Factory cases install the same closure on each iteration. Missing cases include catching the exception and reading its message.

| Case | Pinned PHP | Previous extension | Current extension | Faster than PHP |
| --- | ---: | ---: | ---: | ---: |
| `factoryRequest` | 157.4 | 691.5 | 159.4 | 2/11 |
| `factoryStack` | 224.7 | 1,598.3 | 216.0 | 9/11 |
| `factoryNested` | 227.1 | 1,577.6 | 216.4 | 7/11 |
| `factoryMatch` | 292.0 | 834.2 | 281.4 | 9/11 |
| `factoryOther` | 291.4 | 839.3 | 281.5 | 10/11 |
| `factoryDeferred` | 86.2 | 70.6 | 54.1 | 11/11 |
| `previousNullCookie` | 186.1 | 157.1 | 136.9 | 10/11 |
| `missingRequestSession` | 332.0 | 1,286.3 | 334.8 | 4/11 |
| `missingStackSession` | 364.3 | 1,721.8 | 337.5 | 7/11 |
| `missingEmptySession` | 323.0 | 1,555.3 | 337.5 | 5/11 |

The focused comparison measured lower extension medians in 7 of 10 cases against PHP and 10 of 10 against the previous extension. Calling the factory and setter through generic native callbacks cost about 292 ns for the first request read in an earlier trial. Keeping those calls in the PHP adapter removed that overhead.

The strict run retained the previous 501 cases and added ten. Across seven rounds of 10,000 calls, the extension had lower medians in 476 of 511 cases, including 7 of 10 new cases. In both comparisons, PHP remained faster for `factoryRequest`, `missingRequestSession` and `missingEmptySession`. The performance gate remains open.

## Request and stack session reads

Rust distinguishes a missing session, a factory and a ready session using the typed `Request::$session` field. The Zend bridge checks the declaring class, field metadata and lazy state before lending that field to Rust. It keeps only the class and field offset for the current PHP request. Startup and shutdown clear both. Each read checks the actual slot again, including references and uninitialized properties.

`RequestStack::getSession()` selects the signed current index in Rust. It can copy an initialized session directly from an ordinary request. Overridden methods and lazy objects use the scoped reader. The [deferred session reader](#deferred-sessions-and-request-stacks) now handles absent sessions and factories directly. The direct stack read also yields to execution hooks and Zend observers.

`Request::hasPreviousSession()` checks presence before reading cookies. With a nonempty bag, PHP selects the receiver for `has()` before invoking a session factory or `getName()`. Rust checks membership on the selected map, including null values and numeric string keys. The direct map read is limited to `ParameterBag` itself and the final `InputBag`. Other subclasses retain the scoped callback.

### Session verification

The unchanged HttpFoundation suite matched in both modes with 2,425 tests, 4,657 assertions and 14 inventoried skips on macOS. Six additional cases with 36 assertions bring the supplemental suite to 2,563 tests and 9,769 assertions. Inverting the initialization flag in a private build caused two failures and one error. After restoring Rust, the 756 focused tests passed with 1,783 assertions in both modes.

Pinned PHP, the PHP adapter and the extension agreed on 16,384 sequences with CLI OPcache off and on, then on 64 requests of 256 sequences in one private FPM worker per backend. The probe checked reference changes, cookie keys, factory retries, lazy objects, reentry and 128 collection points. Another 64 requests alternated property layouts in one worker. Suspending 256 stack lookups in a session factory and 256 cookie reads in `getName()` also preserved the original receiver and object lifetimes. Startup and temporary `dl()` loads also passed isolated checks for proxy initialization, object release and binary keys.

### Session measurements

Median nanoseconds per operation on macOS ARM64, PHP 8.5.6 with CLI OPcache and the release extension. Eleven rounds of 100,000 calls alternated fresh processes. The last column counts rounds faster than pinned PHP.

| Scenario | PHP | Extension at `973f2391a0` | Current extension | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| No session | 43.7 | 216.3 | 47.8 | 0/11 |
| Session present | 46.6 | 218.0 | 47.8 | 0/11 |
| Factory present | 46.5 | 218.2 | 47.8 | 1/11 |
| Require an initialized session | 56.5 | 422.1 | 48.4 | 11/11 |
| Ignore an inactive factory | 54.6 | 421.9 | 48.4 | 11/11 |
| Read an initialized session | 54.9 | 384.3 | 51.5 | 11/11 |
| Stack at depth 1 | 114.8 | 1,350.2 | 64.1 | 11/11 |
| Stack at depth 2 | 115.3 | 1,351.1 | 64.0 | 11/11 |
| Stack at depth 32 | 115.1 | 1,344.9 | 64.1 | 11/11 |
| Previous session without a session | 57.9 | 327.3 | 45.4 | 11/11 |
| Previous session without cookies | 80.8 | 450.5 | 66.2 | 11/11 |
| Unrelated cookie | 172.6 | 1,249.3 | 160.9 | 11/11 |
| Matching session cookie | 174.5 | 1,246.4 | 162.3 | 11/11 |

The strict run kept all 148 earlier scenarios and added 13 session cases. In seven rounds of 10,000 calls, 10 session cases and 143 of 161 cases overall had a lower extension median. One earlier case crossed the threshold again. Resetting two rate limiters measured 105.07 ns with the extension against 104.80 ns for PHP. The previous run measured 104.60 ns against 105.32 ns. The performance gate remains open for `stack empty`, `one attribute`, `virtual attribute`, `virtual expression`, `target create`, `sessionAbsent`, `sessionPresent`, `sessionLazy`, `stackMain0`, `stackMain32`, `popEmpty`, `stackCreateEmpty`, `limit reset 1`, `limit reset 2`, `limit reset 64`, `map 1`, `virtual 1`, `virtual 2`.

## Borrowed attribute pairs

[The pair reader](src/http_foundation/matcher/pattern.rs) borrows the current pattern and subject from Zend and ties both lifetimes to the input arrays. The [comparison](src/http_foundation/matcher/attributes.rs) can check an anchored literal or digit sequence without changing either reference count. It retains both strings before invoking PCRE or a PHP callback. The multi-rule snapshot still protects subsequent reads. Missing or non-string subjects stop the scan. Array identity, the order of getters and the first rule needing compilation remain observable.

Once the [bridge](src/zend_bridge.c) has checked the standard ParameterBag layout, it recognizes that class by identity. A subclass continues through its own getter, without repeating the layout check. Lazy bags stay on the scoped path.

[Six additional tests](tests/MatcherPairLifetimeTest.php) cover early exits with referenced subjects, a warning handler replacing the entire map during compilation, and alternating standard and virtual getters. They pass all 54 assertions before and after preload. Restricting the reader to the first rule in a separate build broke five tests in each mode. The full suite retained the original 2,425 HttpFoundation tests, assertion counts and 14 inventoried skips.

The [24 matcher cases](benchmarks/matcher-reads.php) ran for 13 rounds of 30,000 calls each on macOS with OPcache, alternating backend order. Each row gives median nanoseconds per call. Wins count paired rounds faster than pinned PHP.

### Matcher reads at startup

| Case | Pinned PHP | 0bb14e434d | Borrowed pair | Wins |
| --- | ---: | ---: | ---: | ---: |
| `matchRoute` | 145.61 | 95.86 | 90.59 | 13/13 |
| `matchMissing` | 86.54 | 77.84 | 76.80 | 13/13 |
| `matchPair` | 238.81 | 124.15 | 115.36 | 13/13 |
| `matchLate` | 233.90 | 122.96 | 113.87 | 13/13 |
| `matchSequence` | 727.19 | 379.16 | 348.27 | 13/13 |
| `matchOverrideMiss` | 134.49 | 133.49 | 127.48 | 13/13 |
| `matchOverridePair` | 230.91 | 204.33 | 199.38 | 13/13 |

### Matcher reads with preload

| Case | Pinned PHP | 0bb14e434d | Borrowed pair | Wins |
| --- | ---: | ---: | ---: | ---: |
| `matchRoute` | 145.63 | 95.89 | 90.91 | 13/13 |
| `matchMissing` | 86.38 | 77.93 | 76.79 | 13/13 |
| `matchPair` | 236.51 | 124.20 | 115.21 | 13/13 |
| `matchLate` | 234.23 | 125.50 | 113.85 | 13/13 |
| `matchSequence` | 722.24 | 383.04 | 350.54 | 13/13 |
| `matchOverrideMiss` | 134.53 | 133.43 | 129.28 | 12/13 |
| `matchOverridePair` | 230.72 | 204.49 | 199.34 | 13/13 |

The focused comparison of attribute and expression matchers measured 24 lower medians out of 24 at ordinary startup and 24 of 24 with preload. Against the preceding extension the new build led in 21 of 24 cases at ordinary startup and 19 with preload. The full macOS comparison measured 730 lower native medians out of 731 in five rounds of 3,000 operations and 731 of 731 in seven rounds of 3,600 operations. The first run showed no gain on `virtual expression`. The cross-platform check remains open.

The separate `virtual expression` case in the [base group](benchmarks/http-foundation.php) took 246.82 ns against 246.57 ns in PHP in the first full run and 246.39 ns against 246.81 ns in the second. A longer comparison over 17 rounds of 24,000 calls recorded 246.43 ns against 250.79 ns, with lower native times in 13 rounds. The direction varied across runs.

CLI and FPM each matched pinned PHP over 16,384 single-rule and 16,384 three-rule sequences per mode. FPM ran 64 requests in one worker for each backend before and after preload. Each series verified collection through weak references 128 times. The six CLI modes also agreed on 11,232 other matcher cases. PHP 8.5.14 debug passed 173 cases before and after preload. The extension passed all 1,692 focused cases with tracing JIT. The two PHP-only property hook count failures in ServerBag and HeaderBag also occurred on the pinned sources in that extra configuration.

## Single attribute rules

For an ordinary Request and ParameterBag, [Rust](src/http_foundation/matcher/attributes.rs) selects the prepared rules by the identity of the source array. The selected frames borrow their lifetime from the plan. With one rule, [Zend](src/zend_bridge.c) resolves the current key once. A missing or non-string value returns false before either string is copied or PCRE state changes. Otherwise the pair owns both strings for the comparison, so the reader can skip retaining the entire attribute map. Multiple rules still need a snapshot. Virtual getters keep the PHP loop, and patterns needing compilation still reach PHP for normal warning handling.

[Additional tests](tests/MatcherSingleRuleTest.php) cover numeric and binary keys, references, PCRE error state, warning handlers that replace the bag and evict the plan, and a suspended getter during reconstruction. An isolated build treating an absent subject as a match failed seven of the nine tests before and after preload. The final extension passed all 88 assertions in both modes. The original 2,425 HttpFoundation tests retained their assertion counts and 14 inventoried skips.

The [matcher comparison](benchmarks/matcher-reads.php) used 13 rounds of 30,000 calls per case on macOS, with OPcache enabled and backend order reversed on alternating rounds. The tables show median nanoseconds per call. Wins count paired rounds faster than pinned PHP.

### Ordinary startup

| Case | Pinned PHP | cdee49ea4b | Single rule | Wins |
| --- | ---: | ---: | ---: | ---: |
| `matchMissing` | 86.72 | 82.11 | 78.41 | 13/13 |
| `matchScalar` | 91.03 | 82.15 | 78.24 | 13/13 |
| `matchRoute` | 146.07 | 101.23 | 96.73 | 13/13 |
| `matchPrefix` | 142.34 | 116.31 | 111.20 | 13/13 |
| `matchGroup` | 150.90 | 121.85 | 117.44 | 13/13 |
| `matchPair` | 237.46 | 123.55 | 124.74 | 13/13 |
| `matchOverrideMiss` | 134.76 | 131.53 | 132.87 | 11/13 |

### Preloaded classes

| Case | Pinned PHP | cdee49ea4b | Single rule | Wins |
| --- | ---: | ---: | ---: | ---: |
| `matchMissing` | 87.08 | 82.42 | 78.20 | 13/13 |
| `matchScalar` | 91.80 | 82.52 | 78.14 | 12/13 |
| `matchRoute` | 147.44 | 101.18 | 96.86 | 13/13 |
| `matchPrefix` | 143.00 | 116.33 | 111.50 | 13/13 |
| `matchGroup` | 151.61 | 123.11 | 117.99 | 13/13 |
| `matchPair` | 239.33 | 123.87 | 125.44 | 13/13 |
| `matchOverrideMiss` | 135.27 | 131.66 | 133.94 | 12/13 |

The focused comparison of attribute and expression matchers measured 24 lower medians out of 24 at ordinary startup and 24 of 24 with preload. Against the previous extension the new build led in 11 of 24 cases at ordinary startup and 12 with preload. The two-rule and overridden getter cases in the tables still beat PHP but lost time against the previous extension. The full macOS comparison measured 731 lower native medians out of 731 in five rounds of 3,000 operations and 731 of 731 in seven rounds of 3,600 operations. Both local runs passed the strict comparison. The cross-platform check remains open.

CLI results matched pinned PHP on 16,384 single-rule sequences and 11,232 additional cases with OPcache off, on, preloaded, tracing JIT, preloaded tracing JIT and late module loading. FPM repeated 64 requests per worker with 256 sequences per request before and after preload. Weak references cleared in all 128 collection checks per worker. PHP 8.5.14 debug passed 176 cases in both modes. Forcing tracing JIT across all 1,686 focused cases passed with the extension. Both PHP-only runs reproduced the ServerBag and HeaderBag property hook count failures on the pinned sources.

## Missing and non-string attributes

The [Rust pair reader](src/http_foundation/matcher/pattern.rs) returns an optional pair of owned values. Both attribute readers iterate once per live rule, including when a PHP array has holes. The Zend helper dereferences the subject and rejects absent or non-string values before copying either input. It leaves both empty slots untouched on failure. Rust takes ownership of both copies on success, so no reference into the bag survives a PCRE call. An empty rule set still succeeds. The existing PHP loop remains responsible for virtual getters and warnings on uncompiled patterns.

A local comparison against the pinned PHP sources exercised 11,232 matches per backend with packed, sparse and mixed keys, references, missing values, scalar and non-scalar subjects and invalid patterns. Results, warnings and PCRE errors agreed with CLI OPcache off and on. Another 65,536 pairs and 16,384 groups of three matches also agreed. The latter ran through CLI and a persistent FPM worker. A separate lifetime check created 34,816 requests per mode. It observed all 34,816 subject destructors, no retained request or bag through weak references, and a zero-byte change in PHP memory usage over the last 32,768 iterations. The complete comparison includes the unchanged component suites and both Composer loading modes.

The table reports median nanoseconds per operation on macOS arm64 with PHP 8.5.6, CLI OPcache and release builds. The [24 scenarios](benchmarks/matcher-reads.php) ran for 11 alternating rounds of 36,000 iterations. The previous binary is from `eef2da6a35`. The last column counts rounds faster than the pinned PHP implementation.

| Scenario | PHP | Previous | Rust | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| `matchMissing` | 90.2 | 94.7 | 89.5 | 7/11 |
| `matchScalar` | 95.4 | 94.1 | 86.8 | 10/11 |
| `matchEarly` | 144.9 | 99.9 | 99.0 | 11/11 |
| `matchLate` | 255.3 | 131.4 | 127.9 | 11/11 |
| `matchRoute` | 154.5 | 115.3 | 106.6 | 11/11 |
| `matchPair` | 251.8 | 139.5 | 130.8 | 11/11 |
| `matchAlternate` | 304.9 | 208.8 | 181.9 | 11/11 |
| `matchSequence` | 770.1 | 452.2 | 411.9 | 11/11 |

The focused comparison measured lower extension medians in 24 of 24 scenarios. The missing attribute improved in seven of eleven rounds. The difference from PHP is small enough to vary between runs. The full strict run of seven rounds of 10,000 iterations measured 85.9 ns with the extension and 90.7 ns in PHP for a missing attribute. It recorded lower medians in 469 of 501 cases, including 24 of these 24 scenarios. The remaining 32 cases keep the performance gate open.

## Path request matching

[`PathRequestMatcher`](../src/Symfony/Component/HttpFoundation/RequestMatcher/PathRequestMatcher.php) resolves `preg_match` before reading the private pattern and `rawurldecode` afterwards, before calling the request getter. The first call can initialize a lazy matcher or declare a function during the getter. PHP retains namespace overrides and their argument reference behavior. Each match reads the path once. The pattern stays local if that getter changes the matcher, suspends a Fiber or reenters the same method.

The [Rust decoder](src/http_foundation/request/path/query.rs) reads three bytes before writing. A valid escape produces one byte. Otherwise it copies through the byte preceding the next percent sign, preserving malformed and overlapping sequences. It keeps literal plus signs and decodes escaped percent signs once. Both path and expression matchers use the same two short decoded paths. The 256-byte admission limit is unchanged.

[Direct comparisons](src/http_foundation/matcher/path.rs) accept up to 128 literal bytes with optional start and end anchors. Unanchored substring scans require a path of at most 32 bytes. End anchors follow Symfony's `D` modifier, including a final newline. The shortcut requires default PCRE limits, no pending PCRE error and no active observer. The Zend bridge keeps at most two source and pattern pairs for PCRE, with a 4,096-byte limit per framed pattern. It looks up the current compiled entry using PHP's locale and pattern key for every comparison. The extension releases the strings on eviction or request shutdown. No compiled pattern pointer survives the call.

On a cache miss the helper returns the decoded bytes. PHP calls the global matcher, preserving compilation warnings, exception order and `preg_last_error()`. PHP also handles unsupported builds and oversized patterns. A namespace override of the decoder runs at the PHP call site.

### Path matcher validation

The [22 new cases](tests/MatcherSubjectTest.php) passed with 202 assertions on pinned PHP, the PHP adapter and the extension. Replacing the prefix comparison with a suffix comparison in a separate build broke two cases. [The JIT check](integration/path-match.php) exercises 4,096 iterations per early and late namespace override, with and without preload. The PHP 8.5.14 debug build passed 249 focused cases and 1,339 assertions in both configurations.

A local comparison exercised 16,384 sequences per configuration across pinned PHP, the PHP adapter and the previous and current extensions. CLI with OPcache off, on and under tracing JIT agreed with dynamic loading. Two FPM runs reused one worker for 64 requests each with and without preload. Each worker agreed across all four implementations. Another 36 comparisons varied function declaration order, lazy initialization and getter overrides. An exhaustive decoder comparison checked every byte pair after a percent sign with four prefixes, plus 320 short tails. All 262,464 comparisons agreed with `rawurldecode()` in each of the three CLI JIT configurations.

### Path matcher measurements

Each local comparison ran in 11 rounds on PHP 8.5.6 with OPcache on macOS arm64. Three separate processes used pinned PHP, the preceding extension and PHP sources at `95d1f011ed`, and the current code. Their order reversed on alternating rounds. The 30 matching scenarios used 12,500 calls per round with reused and newly constructed matchers. The 40 decoding scenarios used 2,600 matches at five lengths and eight distributions of escaped and malformed bytes. All measurements include the getter call.

The new matcher had a lower median in 30 of 30 matching cases against PHP and 30 of 30 against the previous extension. The decoder comparison measured 40 of 40 and 40 of 40 respectively. Times are nanoseconds per match. The last column compares the extension against pinned PHP in paired rounds.

| Scenario | Pinned PHP | Previous extension | Extension | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| Exact path | 157.0 | 136.2 | 102.5 | 11/11 |
| Prefix | 149.3 | 141.9 | 95.6 | 11/11 |
| Suffix | 152.1 | 141.1 | 98.5 | 11/11 |
| Substring | 151.5 | 143.8 | 103.9 | 10/11 |
| Missing prefix | 145.6 | 135.5 | 98.4 | 11/11 |
| Escaped space | 148.7 | 132.2 | 94.9 | 11/11 |
| Double encoding | 145.4 | 135.7 | 123.1 | 11/11 |
| Alternation and digits | 160.9 | 141.4 | 127.3 | 11/11 |
| Construct and match alternation | 207.6 | 186.5 | 173.1 | 11/11 |
| Two captures | 166.7 | 147.8 | 132.9 | 11/11 |
| Repeated escaped spaces | 529.3 | 517.9 | 361.1 | 11/11 |
| 512 bytes of malformed escapes after the slash | 647.3 | 647.2 | 462.8 | 11/11 |
| 4,096 bytes of escaped spaces after the slash | 2,772.2 | 2,765.1 | 1,464.0 | 11/11 |
| 4,096 bytes with sparse escapes after the slash | 3,350.8 | 3,389.0 | 2,003.0 | 11/11 |

The full comparison ran five rounds of 3,000 operations. The extension recorded 642 lower medians out of 647. Alternating paths measured 198.0 ns against 271.7 ns on PHP. The four JSON controller workloads still use PHP routing, kernel and container services.

## Attribute matchers and expression paths

[Attribute matching](src/http_foundation/matcher/attributes.rs) keeps up to eight pairs of source arrays and prepared frames in a request-local PHP static. They share a budget of 64 rules. The reader tests array identity because an equal array may contain a new reference. It declines oversized backing tables, mutable rules and uninitialized lazy bags. The cache holds only rule arrays and their prepared strings. It never keeps a matcher, request, attribute bag or subject.

An ordinary request with a concrete ParameterBag reads the current values in Rust. An overridden getter can replace the bag or reenter the matcher. The PHP loop therefore reads the current bag for each key and calls the same Rust comparator. With ordinary PCRE limits, no pending PCRE error and no observer, Rust handles short anchored ASCII literals and positive-length digit patterns. The shorthand `\d` also requires ASCII character tables. All other patterns use PHP's regex engine. PHP receives the remaining keyed frames on a compilation miss so an invalid pattern still raises a warning on every attempt. A namespace replacement for `preg_match` keeps the original PHP call.

[Expression paths](src/http_foundation/request/path/query.rs) use a single percent-decoding pass for known by-value readers. Plain paths share the input string. Escaped paths use a fresh writable string. A plus sign remains literal. The decoder shares hexadecimal parsing with the query reader. Getter order, reference snapshots and local decoder functions remain observable.

### Compatibility

The [32 new cases](tests/MatcherReadTest.php) add 735 assertions per backend. A local build with the literal comparison reversed, a single cache slot and incorrect hexadecimal conversion failed 27 tests. The restored release passed all of them. The 123 existing Symfony matcher tests and 226 earlier matcher boundary tests passed in both modes. Reflection agreed on 111 methods across six classes.

Separate local comparisons with pinned Symfony and both adapters agreed on 65,536 pairs of attribute matches with four locales, JIT on and off, varying limits and prior errors. All 65,536 possible byte pairs following a percent sign matched `rawurldecode()`. A second test compared 16,384 groups of three matches and checked that requests and bags were released. Expression checks covered 16,384 contexts per getter mode. Each comparison ran with CLI OPcache off and on. Both the attribute groups and the expression contexts also matched across 64 requests of 256 groups in a single FPM worker per backend. Loading the module at startup and dynamically each passed 3,000 matches across 40 classes.

### Timings

The [24 comparisons](benchmarks/matcher-reads.php) use macOS arm64, PHP 8.5.6, CLI OPcache and release builds. The medians below are nanoseconds per operation over 11 alternating rounds of 36,000 iterations. The previous build is `ca00432e84`. The last column counts rounds faster than pinned PHP.

| Scenario | PHP | Previous | Rust | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| `matchRoute` | 149.3 | 153.0 | 109.7 | 11/11 |
| `matchPrefix` | 143.4 | 152.5 | 122.2 | 11/11 |
| `matchGroup` | 153.1 | 153.1 | 129.0 | 11/11 |
| `matchNumeric` | 145.2 | 154.4 | 103.3 | 11/11 |
| `matchMiss` | 140.1 | 148.8 | 100.3 | 11/11 |
| `matchMissing` | 88.0 | 124.0 | 90.4 | 0/11 |
| `matchScalar` | 91.9 | 123.1 | 89.4 | 10/11 |
| `matchPair` | 240.2 | 248.5 | 132.1 | 11/11 |
| `matchMixed` | 337.4 | 296.3 | 169.5 | 11/11 |
| `matchEarly` | 136.9 | 200.7 | 95.8 | 11/11 |
| `matchLate` | 237.3 | 240.6 | 124.0 | 11/11 |
| `matchAlternate` | 289.5 | 1116.8 | 201.3 | 11/11 |
| `matchSequence` | 732.2 | 2471.5 | 426.7 | 11/11 |
| `matchOverride` | 144.9 | 145.5 | 138.4 | 11/11 |
| `matchOverrideMiss` | 135.5 | 143.5 | 132.6 | 10/11 |
| `matchOverrideMixed` | 321.5 | 342.5 | 282.5 | 11/11 |
| `matchOverrideNumeric` | 141.1 | 147.8 | 131.8 | 11/11 |
| `matchOverridePair` | 233.7 | 259.6 | 200.6 | 11/11 |
| `matchOverrideAlternate` | 283.3 | 994.4 | 261.5 | 11/11 |
| `matchEncoded` | 899.0 | 428.7 | 421.7 | 11/11 |
| `matchPlain` | 894.9 | 423.4 | 406.4 | 11/11 |
| `matchBinary` | 902.0 | 431.2 | 430.8 | 11/11 |
| `matchMalformed` | 894.8 | 425.2 | 425.4 | 11/11 |
| `matchExpressions` | 1791.8 | 859.7 | 833.6 | 11/11 |

The focused run recorded lower extension medians in 23 of 24 cases against pinned PHP and 23 of 24 against the previous extension. The focused run did not show a gain for `matchMissing`. The full strict run of seven rounds of 10,000 iterations recorded lower medians in 461 of 501 cases, including 23 of 24 new cases. No gain was measured for `matchMissing`. A single ordinary attribute took 111.7 ns with the extension and 147.9 ns with pinned PHP. A single overridden attribute took 122.1 ns with the extension and 126.5 ns with pinned PHP. The overridden expression took 275.5 ns with the extension and 246.4 ns with pinned PHP. The remaining 40 cases keep the strict comparison open.

## Expression matcher context construction

`ExpressionRequestMatcher` selects its evaluator and expression before reading the request. The first call uses the PHP reader to resolve the namespaced `rawurldecode` at the same point as the original implementation. Rust checks the four getter signatures and decoder binding after the read succeeds. Zend remembers at most 16 class entries and boolean decisions per request. A new class beyond the limit starts a fresh table. The table contains no objects, paths or attribute values.

For ordinary by-value getters, PHP calls each method directly in the original order. The [direct reader](#expression-reader-selection-and-path-reuse) fills the six fields in the evaluation call. The callback reader retains the layout defined in Rust. Only an immutable layout with interned keys and null slots can be shared across requests. Temporary module loads construct the layout locally. The callback reader still handles reference returns and local decoder functions. Every evaluation reads the current attribute bag. The evaluator can retain its copy, recurse, throw or suspend a fiber.

### Validation

The original HttpFoundation suite matched in both modes with 2,425 tests, 4,657 assertions and 14 inventoried skips. Three new cases add 20 assertions to the supplemental suite (2,557 tests, 9,733 assertions). Substituting the method for the path in a private build caused two failures. The 349 focused tests passed in both modes after restoring the bridge.

A separate comparison exercised by-value and by-reference getters against pinned Symfony, the PHP adapter and the extension. Each variant matched on 16,384 contexts with CLI OPcache off and on, then on 64 requests of 256 contexts in one FPM worker. The checks included exceptions, invalid bytes and 128 collection checks per worker. Installing a namespace decoder before matching, inside the method getter or after warmup also matched pinned PHP. A separate 3,000-match loop across 40 classes checked the table bound and request collection with the extension loaded at startup and through `dl()`, both with and without CLI OPcache.

### Timings

The table shows median nanoseconds per operation on macOS ARM64 with PHP 8.5.6 and CLI OPcache. Eleven rounds of 100,000 operations alternated fresh processes. The last two rows perform two matches per operation. The final column counts rounds faster than pinned PHP.

| Scenario | PHP | Extension at `45a689dd41` | Current extension | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| Ordinary request with 32 attributes | 880.9 | 840.9 | 730.0 | 11/11 |
| Overridden getters and attribute bag | 241.5 | 369.3 | 273.1 | 0/11 |
| Alternating encoded paths | 278.7 | 413.9 | 317.2 | 0/11 |
| Unescaped path | 270.0 | 404.7 | 307.5 | 0/11 |
| Two instances of the same subclass | 526.5 | 793.4 | 606.5 | 0/11 |
| Two different subclasses | 617.4 | 883.2 | 675.4 | 0/11 |

The strict run used seven rounds of 10,000 operations across all 148 scenarios. The extension had a lower median in 134 cases. The ordinary expression took 727.8 ns against 887.3 ns for pinned PHP. The virtual expression took 273.4 ns against 241.8 ns. The performance gate remains open for `stack empty`, `one attribute`, `virtual attribute`, `virtual expression`, `target create`, `stackMain0`, `stackMain32`, `popEmpty`, `stackCreateEmpty`, `limit reset 1`, `limit reset 64`, `map 1`, `virtual 1`, `virtual 2`.

### Expression reader selection and path reuse

The first successful read in `ExpressionRequestMatcher::matches()` binds the decoder at its original PHP call site. Rust checks the four getter signatures and the decoder binding. Zend records the decision against the exact class for this request. A standalone call to a helper, a failed getter and a suspended reader cannot independently enable direct reads. A nested match may finish first. The reader table recognizes that entry when the outer call resumes.

The warm path uses the direct Zend class check and native path decoder. PHP fills the six fields in order in the call to `evaluate()`, avoiding a second six-argument call into the extension. Reference-returning getters, namespaced decoders and the preceding extension use the scoped reader. Older adapters can still call `symfony_rust_matcher_values()` and `symfony_rust_matcher_reader_modes()`.

Rust marks a path reusable only if it decoded at least one escape and the original input was at most 256 bytes. Zend keeps two pairs of input and output strings. A hit compares the full bytes including embedded zeroes. A miss replaces the older pair. Every caller receives its own string reference. Eviction and request shutdown release those references. The cache holds no request, attribute bag or evaluation result.

The [four boundary tests](tests/MatcherPathReuseTest.php) passed with 76 assertions against pinned PHP, the PHP adapter and the extension. They exercise suspended evaluations during eviction, binary strings, mutation, recovery after exceptions and reference getters. The [JIT probe](integration/matcher-reuse.php) checks early and late function overrides over 4,096 iterations each, before and after preload. Both checks caught a private implementation returning the newer result on a hit in the older slot.

Pinned PHP, the PHP adapter, the preceding extension and the current build agreed on 16,384 evaluations per getter mode (by value or by reference) with CLI OPcache off, on and with tracing JIT. Each FPM run used 64 requests of 256 evaluations per mode in a single worker, with and without preload. The extension started each request without a bound reader, including for a preloaded Request class. A separate 3,000-match check cycled through 40 classes at startup and with `dl()`, with CLI OPcache off and on.

Median nanoseconds per operation on macOS ARM64 with PHP 8.5.6 and CLI OPcache follow. Each of 11 alternating rounds used 100 warmup operations and 120,000 timed operations per case. The last two cases perform two evaluations. The last column compares the new build with pinned PHP.

| Scenario | Pinned PHP | `1d4f5fcc27` | New reader | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| Ordinary request with 32 attributes | 910.0 | 421.7 | 390.7 | 11/11 |
| Overridden getters and attribute bag | 249.3 | 278.7 | 247.5 | 8/11 |
| Alternating encoded paths | 289.2 | 305.9 | 273.8 | 11/11 |
| Unescaped path | 279.5 | 275.8 | 258.4 | 11/11 |
| Two instances of one subclass | 544.2 | 583.8 | 525.7 | 11/11 |
| Two different subclasses | 634.1 | 680.3 | 631.6 | 5/11 |

A separate run of 11 rounds with 220,000 calls confined to overridden getters measured 250.6 ns in pinned PHP, 278.2 ns in the preceding extension and 244.5 ns with this reader. The gap for alternating subclasses was small and inconsistent across rounds.

The strict run measured lower medians in 642 of 647 cases over five rounds of 3,000 operations. The check exited with status 1. The cases without a measured gain were `missing`, `virtual expression`, `inputInitial`, `limit reset 1`, `limit reset 16`. The component performance requirement remains open.

The short full run measured 248.0 ns on pinned PHP and 250.0 ns with the extension for `virtual expression`. A separate comparison with `--matcher-reads` used 11 rounds of 30,000 operations on all 54 standard and matcher cases. It measured 250.1 ns and 249.1 ns for that case and recorded lower extension medians in 53 of 54 cases. The only slower case in the longer run was `alternating paths`, which calls two PathRequestMatcher instances. The results do not establish a consistent win for every subclass.

## Request body reads

The direct path reads the current `Request::$content` slot. It can return a string with its original bytes or rewind an ordinary `php://memory` or `php://temp` stream. Each resource requested from a string is independent. A replacement wrapper, a stream with filters, a write that can spill to disk, a closed resource or a read from `php://input` keeps the scoped operations below. The bridge checks the class, property layout, lazy state, observers and namespace functions. It retains offsets for the current PHP request. No decoded payload or stream is cached.

Rust checks the populated form before reading the body. PHP clones that bag and constructs a fresh `InputBag` for a decoded array. Empty input yields an empty bag or the original exception from `toArray()`. For [compact JSON objects and lists](#compact-json-objects-and-lists) up to 65,536 bytes, Rust builds a fresh Zend array with up to 16 nested containers. It accepts UTF-8 strings without escapes, booleans, null, decimal integers, arrays and objects with ordinary keys. A partial match is discarded before PHP decodes the complete original bytes. PHP retains numeric key handling, escapes, fractions, depth errors and exception messages. Streams are read only once per decode.

The POST benchmark exposed another cost in `getInt()`. The direct reader accepts native integers and plain decimal strings that fit a PHP integer. It uses Zend's key lookup, observes live references and distinguishes a missing field from a stored null. Noncanonical values, overridden filters, objects and conversion errors keep PHP filter and exception semantics.

[BodyReadTest.php](tests/BodyReadTest.php) adds 30 cases with 199 assertions. An isolated PHP process verifies that each decoder and filter call site respects namespace overrides and keeps its first binding until request shutdown. A separate build with the boolean and floating point classifications confused failed two of those cases. The original Request, InputBag and ParameterBag suites passed with 664 tests and 1,488 assertions per backend. Local comparisons used the pinned PHP sources, the PHP adapters and the extension.

- 16,384 sequences matched with CLI OPcache off, with CLI OPcache on and over 64 requests in a reused FPM worker per backend. Weak references cleared in all 128 checks per configuration.
- Another 65,536 generated JSON inputs matched, including 25,365 decoded collections and 40,171 errors. All 65,536 integer conversion results or exceptions matched.
- Fifteen routed controller responses or errors agreed in both CLI modes with a compiled PHP service container. The controller read the JSON body and the selected form or JSON payload.
- A single FPM worker handled 64 alternating class layouts. Separate workers agreed on all 64 combinations of early and late function binding for JSON and filters. The three direct functions matched their stubs and supported dynamic and startup loading. A 100,000-iteration stream and payload probe measured no growth in live Zend allocations after warmup and garbage collection in either CLI mode.

### Body timings

Add `--request-body` to [the comparison](README.md#url-resolution-and-performance). The following values are median nanoseconds per operation on Apple Silicon with PHP 8.5.6 and CLI OPcache. Eleven rounds alternated fresh processes with 20,000 iterations per case. The collection contains 40 nested objects. `bodyNewRequest` creates a POST request and reads the integer ID from its JSON payload. Every iteration validates its result.

| Benchmark | PHP `42c5c3beed` | Extension `ca19a5b919` | Current extension | Faster than PHP |
| --- | ---: | ---: | ---: | ---: |
| `bodyString` | 56.6 | 706.2 | 50.2 | 11/11 |
| `bodyEmpty` | 56.6 | 706.6 | 50.1 | 11/11 |
| `bodyZero` | 56.5 | 705.8 | 50.1 | 11/11 |
| `bodyBinary` | 56.6 | 705.1 | 50.1 | 11/11 |
| `bodyStream` | 154.5 | 795.2 | 142.4 | 11/11 |
| `bodyHandle` | 69.2 | 677.8 | 63.3 | 11/11 |
| `bodyAsResource` | 344.4 | 1265.8 | 331.9 | 11/11 |
| `bodyArray` | 227.1 | 1461.3 | 190.7 | 11/11 |
| `bodyNested` | 530.3 | 1793.8 | 491.6 | 11/11 |
| `bodyCollection` | 25079.1 | 26436.0 | 16278.7 | 11/11 |
| `bodyStreamJson` | 303.9 | 1527.4 | 250.5 | 11/11 |
| `bodyPayload` | 333.4 | 1906.2 | 278.4 | 11/11 |
| `bodyNestedPayload` | 633.8 | 2231.1 | 575.9 | 11/11 |
| `bodyCollectionPayload` | 25289.6 | 27076.4 | 16436.2 | 11/11 |
| `bodyStreamPayload` | 406.2 | 1965.4 | 339.4 | 11/11 |
| `bodyForm` | 113.5 | 684.3 | 111.1 | 11/11 |
| `bodyNoPayload` | 173.8 | 1509.7 | 134.3 | 11/11 |
| `bodyNoArray` | 455.4 | 2078.7 | 436.7 | 11/11 |
| `bodySyntax` | 873.8 | 2623.3 | 824.4 | 11/11 |
| `bodySyntaxPayload` | 904.9 | 2884.6 | 830.9 | 11/11 |
| `bodyEncoding` | 857.7 | 2614.3 | 811.3 | 11/11 |
| `bodyEncodingPayload` | 887.1 | 2871.7 | 816.3 | 11/11 |
| `bodyScalar` | 534.1 | 2382.2 | 506.0 | 11/11 |
| `bodyScalarPayload` | 561.1 | 2633.0 | 516.2 | 11/11 |
| `bodyNewRequest` | 1733.4 | 5303.5 | 1516.8 | 11/11 |

The focused run recorded lower medians than pinned PHP in 25 of 25 cases and lower medians than the previous build in 25 of 25. The combined strict run measured lower medians in 293 of 321 cases, including 25 of these 25, across seven rounds of 10,000 operations. These timings come from an isolated rerun. A first pass that overlapped the Composer lifecycle checks showed lower medians in 290 of 321 cases and in all 25 new cases. Across the two runs, 23 cases had no measured gain in either. The strict comparison still exits with a failure. The isolated run had no measured gain for `stack empty`, `one attribute`, `virtual attribute`, `virtual expression`, `target create`, `sessionAbsent`, `sessionPresent`, `sessionLazy`, `methodCached`, `parameterValue`, `parameterDefault`, `parameterNull`, `parameterReference`, `serverValue`, `serverPresent`, `inputMap`, `stackParent0`, `stackMain0`, `stackMain32`, `popEmpty`, `stackCreateEmpty`, `limit reset 1`, `limit reset 2`, `limit reset 16`, `limit reset 64`, `map 1`, `virtual 1`, `virtual 2`.

A separate OPcache-enabled FPM probe constructed a POST request, selected its JSON payload, read two integer fields and decoded the body again for the nested list. The median was 2,350.3 ns with the extension and 2,788.7 ns with pinned PHP. The extension had a lower median in 6 of six alternating worker pairs. Each worker served one warmup and nine timed requests of 10,000 iterations each. The timing excludes transport and controller execution.

## Request globals and body boundary

| Surface | Rust responsibility | Retained PHP or Zend boundary |
| --- | --- | --- |
| createFromGlobals | Strict PUT/DELETE/PATCH/QUERY selection and factory invocation with parsed or original bags | Live superglobal reads, suppressed request_parse_body, RequestParseBodyException fallback and late static factory scope |
| getContent | Resource/string selection, rewind order, independent temporary streams and null/false cache policy | Live resource validation, PHP stream wrappers, property reads/writes and stream I/O |
| getPayload | Form precedence, rereading the bag before cloning, empty-body handling and array validation | Hooked property access, clone, virtual getContent and InputBag construction |
| toArray | Empty-body rejection and decoded-array validation | Virtual getContent, Zend JSON decoding and exact exception formatting/chaining |

Content is reread at each original property access; a hook can return a different value between validation and stream I/O.
Closed resources are distinguished from live resources using Zend's is_resource operation.
Stream objects keep their identity and original cursor changes; string-backed streams are independent.
JSON decoding keeps the original depth, bigint handling, weak coercion and exception classes.
The content local stays PHP-owned through the decode assignment and catch scope, so Stringable destruction during assignment is caught in the same place.
A finally block clears that local when leaving the native call, preventing callback captures from delaying a destructor after a decode error.
Without that cleanup, the new invalid-JSON destructor case escapes the expected exception handler; with it, both backends retain the same previous-exception chain.
Errors from overridden getContent methods occur outside the decode catch and remain unchanged.
The direct and scoped paths preserve the same public and protected Symfony API.

## Compact JSON objects and lists

Both `Request::toArray()` and `Request::getPayload()` use the [bounded reader](src/http_foundation/request/body/compact.rs) when the decoder binding and body permit it. The reader now accepts small collections and root objects. Each call builds independent arrays, including nested values. Duplicate keys retain the position of the first occurrence and the value of the last one.

Only decimal tokens with an optional leading minus and no redundant leading zeros reach integer conversion. An integer outside the platform range keeps the original sign and digits as a string, matching `JSON_BIGINT_AS_STRING`. A decimal point, exponent or unexpected delimiter invalidates the partial result. PHP receives the entire original string, including bytes already read from a stream. The existing JSON error state survives a throwing decode.

[Twelve additional cases](tests/RequestObjectBodyTest.php) cover the platform limits, duplicate keys and valid and invalid suffixes after a large integer. Replacing overflowing integers with zero in an isolated build caused two failures. Another 1,442 decodes per implementation checked byte and nesting limits, numeric forms and exception state against PHP, including the boundaries at 65,535, 65,536 and 65,537 bytes.

The same 16,384 sequences ran against pinned PHP, the PHP adapter, the previous extension and the new build. Each sequence decoded the body three times and recorded values or exceptions, stream positions and JSON error state. CLI results agreed with OPcache off, on and under tracing JIT. FPM agreed with and without preload over 64 requests per worker, with 256 sequences per request and 128 garbage collection checks per worker.

### JSON scalar diagnostics

Both public readers reject a scalar at the root of a JSON document. The [Rust classifier](src/http_foundation/request/body/scalar.rs) recognizes complete booleans, null, numbers and strings. It checks integral tokens against the platform range for `JSON_BIGINT_AS_STRING`. It can name an exponent or fraction as a float without computing its value. This scan covers up to 4,096 bytes and accepts a quoted string without surrounding whitespace up to 65,536 bytes. A nonempty form takes precedence over the body.

Scalar strings, object keys and string values in compact collections share a [quoted string reader](src/http_foundation/request/body/text.rs). It borrows plain strings, checks blocks of 32 bytes for quotes, backslashes and control characters, and uses the pinned [simdutf8 dependency](Cargo.toml) for plain strings of 64 bytes or more. Simple escapes use a temporary buffer. Unicode escapes, malformed tokens and unsupported forms reach the original decoder with the complete string. Zend still owns the decoder exception and the JSON error state.

The two methods resolve `json_decode()` and `get_debug_type()` independently. An array or a syntax error reaches the decoder without reaching the scalar diagnostic. A direct call to the extension helper binds neither function for the public methods. The [bridge](src/zend_bridge.c) checks the active method when a function first resolves. Rust remembers the choices until the PHP request ends, including subsequent reads on subclasses.

[34 additional cases](tests/RequestScalarBodyTest.php) pass with 361 assertions per backend. In a separate build, an incorrect boolean type and a broken newline escape triggered five test failures. The [function probe](integration/scalar-functions.php) checks seven declaration orders with and without preload. The earlier extension differed from PHP in four of them. A reused FPM worker also matched 64 alternating requests per configuration, including early overrides after a previous request had already resolved both functions.

The local differential run covered three groups of 16,384 sequences for scalars and malformed inputs, collections, and strings near byte boundaries. Each recorded three reads, results or exceptions, stream positions and JSON error state. CLI with OPcache off, on and under tracing JIT and FPM with and without preload matched the pinned component. A PHP 8.5.14 debug build passed 98 focused tests and 727 assertions per preload configuration.

The local macOS arm64 comparison used PHP 8.5.6 with CLI OPcache. Eleven alternating rounds measured 7,200 calls per case for the 25 request body workloads and 7,400 for each of 20 additional scalar workloads. The new build had lower medians than pinned PHP in 25 of 25 and 20 of 20 respectively. Times below are nanoseconds per public read including error handling. The last column counts rounds faster than pinned PHP.

| Case | PHP at `42c5c3beed` | Extension at `30a8df2162` | New build | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| bodyScalar | 551.3 | 521.2 | 515.0 | 11/11 |
| bodyScalarPayload | 583.9 | 535.7 | 517.0 | 11/11 |
| bodyForm | 116.7 | 102.8 | 98.8 | 11/11 |
| bodyNoArray | 472.7 | 459.5 | 457.0 | 11/11 |
| bodyCollection | 27,350.2 | 16,931.3 | 17,795.8 | 11/11 |
| bodyCollectionPayload | 26,516.0 | 17,038.4 | 17,881.9 | 11/11 |
| float-toArray | 660.1 | 595.2 | 464.0 | 10/11 |
| max-toArray | 589.3 | 508.8 | 489.8 | 10/11 |
| big-getPayload | 583.6 | 498.7 | 500.4 | 11/11 |
| short-getPayload | 601.7 | 501.9 | 478.3 | 11/11 |
| stream-toArray | 654.4 | 565.5 | 569.4 | 11/11 |

The short-key scan reduced the overhead for nested objects. The 40-item collection still took 5.1% longer than the previous extension and 34.9% less time than pinned PHP.

The [new benchmark](benchmarks/request-json.php) groups the 20 extra scalar inputs and 48 string cases under `--request-json`. The existing `--request-body` group retains its 25 cases. A separate run varied length, encoding and simple escapes across 48 string workloads, with 11 rounds of 2,400 calls. The new reader recorded 48 lower medians than pinned PHP and 45 lower than the preceding extension. The following readings use the same units as above.

| Case | PHP at `42c5c3beed` | Extension at `30a8df2162` | New build | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| scalar-1024-latin | 1,137.0 | 1,058.3 | 524.0 | 11/11 |
| object-1024-latin | 1,001.6 | 1,461.5 | 351.3 | 11/11 |
| object-1024-mixed | 1,065.9 | 1,480.4 | 388.5 | 11/11 |
| object-3968-escaped | 11,193.4 | 11,143.4 | 4,389.4 | 11/11 |
| scalar-8192-escaped | 22,650.1 | 22,461.4 | 8,751.2 | 11/11 |

### JSON request integers

The [Linux comparison at `640e9ded2a`](https://github.com/taciclei/symfony/actions/runs/50467460212/job/155720910931) left two cases behind PHP. In both, a 4,097-digit integer exceeded the general scalar scanner's limit. The benchmark keeps the original `fallback-toArray` and `fallback-getPayload` names.

The [Rust integer reader](src/http_foundation/request/body/integer.rs) handles plain decimal integer tokens between 32 and 65,536 bytes, including an optional minus sign. Every valid token in this range exceeds the platform integer range. The reader checks the first digit and scans ASCII digits in blocks of 32 bytes and a remaining tail. Only a complete match selects the `string` diagnostic required by `JSON_BIGINT_AS_STRING`. Leading zeroes, fractions, exponents, whitespace and invalid bytes still go through the general scalar rules or PHP's decoder. The decoder and type function checks stay in place.

Inside [compact collections](src/http_foundation/request/body/compact.rs), Rust accumulates the first nine digits while reading them. The longer path checks the remaining digits and the platform range, preserving the original sign and bytes on overflow. A leading zero followed by another digit rejects the compact parse. Any unsupported suffix sends the complete original input to PHP.

[Four additional tests](tests/RequestIntegerBodyTest.php) cover signs, block boundaries, malformed bytes, lists, objects, exponents and the length limits. In a separate build, dropping the first byte on overflow and accepting invalid tails made all four tests fail. Two additional Rust tests check every lane in multiple block sizes and signed boundary tokens. A local comparison used 16,384 sequences, each with three reads, stream positions, decoder errors and cycle collection. Pinned PHP, the PHP adapter and both extension builds agreed in CLI with OPcache off, on and under tracing JIT and on reused FPM workers with and without preload. Late loading and a PHP 8.5.14 debug build matched the same CLI digest.

The macOS arm64 comparison below used PHP 8.5.6 with CLI OPcache and 11 alternating rounds of 4,500 calls per workload. Numbers are median nanoseconds per public read. The last column counts paired wins over pinned PHP.

| Workload | Pinned PHP | Extension at `640e9ded2a` | Current | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| fallback-toArray | 2,462.3 | 2,397.4 | 710.2 | 11/11 |
| fallback-getPayload | 2,487.6 | 2,767.2 | 713.6 | 11/11 |
| bodyArray | 256.5 | 164.6 | 164.9 | 10/11 |
| bodyNested | 611.9 | 485.2 | 392.8 | 9/11 |
| bodyNestedPayload | 766.9 | 494.5 | 455.7 | 10/11 |
| bodyCollection | 31,929.5 | 21,238.0 | 20,839.7 | 11/11 |
| bodyCollectionPayload | 32,481.7 | 20,777.4 | 19,944.2 | 10/11 |

The combined [body](benchmarks/request-body.php) and [JSON](benchmarks/request-json.php) comparison showed lower native medians on 91 of 93 workloads. Cases without a measured gain were `false-getPayload`, `scalar-16-mixed`. The single `bodyArray` comparison against the previous extension was within one nanosecond. In the longer full comparison, all 93 body and JSON cases had lower medians than PHP. In particular, the 4,097-digit scalar took 635.2 ns in `toArray()` and 635.9 ns in `getPayload()`, compared with 2,186.9 and 2,253.3 ns in PHP. The [development plan](DEVELOPMENT_PLAN.md#stage-1-eventdispatcher) records the remaining slower cases across both full runs.

### Compact JSON keys

[The collection reader](src/http_foundation/request/body/compact.rs) delegates documents with a key starting with a digit or a minus sign to PHP. All remaining keys are strings. Passing an explicit `ArrayKey::Str` to Zend avoids asking the binding to decide again whether to convert the key to an integer. It borrows the key only for insertion and keeps no state between fields.

A local experiment compared the same code with a 16-slot table of previously seen keys. That table reduced the 40-item read to 16,429.1 ns versus 16,830.5 ns with the explicit key alone. The simpler change was faster on the single nested object (367.3 versus 372.5 ns) and avoids retaining any Zend string for reuse. The table stayed out of the extension.

An additional 16,384 sequences checked key lengths, integral spellings, collisions, duplicate order, nested replacements, invalid tails and streams. Results matched pinned PHP with OPcache off, on and under tracing JIT, and on reused FPM workers with and without preload. The PHP 8.5.14 debug build matched the same inputs.

The final build ran the 25 `--request-body` cases over 11 alternating rounds of 7,200 calls on macOS arm64 with PHP 8.5.6. Times are median nanoseconds per public read. The last column compares paired rounds to the preceding extension.

| Case | Pinned PHP | Extension at `f2f109dc9f` | Explicit key | Faster than previous |
| --- | ---: | ---: | ---: | ---: |
| bodyArray | 238.9 | 149.0 | 141.5 | 9/11 |
| bodyNested | 559.5 | 394.8 | 372.2 | 11/11 |
| bodyNestedPayload | 668.5 | 444.1 | 435.4 | 9/11 |
| bodyCollection | 27,303.9 | 17,783.0 | 16,804.6 | 10/11 |
| bodyCollectionPayload | 26,698.0 | 17,831.9 | 16,946.4 | 10/11 |

### Compact JSON measurements

The [Linux run at `7ca60ce5ab`](https://github.com/taciclei/symfony/actions/runs/50451046725/job/155669271458) measured 641 lower native medians out of 647. String body access fell from 58.5 ns in PHP to 39.0 ns in the extension. The separate nested JSON comparison had varied across local runs, prompting the change to the compact reader.

The table reports median nanoseconds for the [request body workloads](benchmarks/request-body.php) over 11 rounds of 6,400 operations on macOS ARM64 with PHP 8.5.6 and CLI OPcache. The order of the three builds alternated each round.

| Operation | Pinned PHP | Extension at `7ca60ce5ab` | Compact reader |
| --- | ---: | ---: | ---: |
| Small object | 233.3 | 199.2 | 143.6 |
| Nested object with large integer | 543.2 | 510.1 | 368.6 |
| List of objects | 26143.1 | 17296.0 | 16947.4 |
| Stream | 314.1 | 252.5 | 194.9 |
| Small object as input bag | 339.9 | 266.2 | 209.5 |
| Nested object as input bag | 658.1 | 574.4 | 435.9 |
| List as input bag | 26319.6 | 17441.1 | 17012.2 |
| Stream as input bag | 421.2 | 323.4 | 269.6 |
| Syntax error | 909.0 | 843.4 | 856.4 |
| Invalid encoding | 895.1 | 831.0 | 840.2 |

The dedicated comparison measured 25 lower native medians out of 25 body operations. Compared with the preceding extension, 14 of the 25 medians improved. Syntax and encoding failures through both public readers took 4–13 ns longer than in that build. The first version allocated a table for truncated input. Checking the opening and closing delimiters before allocation reduced the syntax error median from 868.8 ns to 856.0 ns in a separate eleven-round comparison.

The [controller comparison](benchmarks/json-controller.php) sent POST requests to `/items/42` through the PHP container, RouterListener, HttpKernel, a controller service and JsonResponse. It used the pinned EventDispatcher and HttpFoundation together for the PHP baseline. Each call created the request, handled it, checked the exact response body, status, content type and empty request stack, then terminated the kernel. The expected status was 201 for valid bodies and 400 for truncated input.

Run the [comparison tool](tools/benchmark-json-controller.py) from the repository root with a release build.

```sh
python3 rust/tools/benchmark-json-controller.py --rounds 11 --iterations 2500 --json controller.json
```

Each round warmed the route with 100 requests before timing 2,500 more per case. The results are median microseconds per request over 11 alternating rounds. The final column counts rounds faster than pinned PHP. Container compilation, network I/O, persistence and templates were outside the timed interval.

| Body | Pinned PHP | Extension | Faster rounds |
| --- | ---: | ---: | ---: |
| Nested item with a large ID | 21.95 | 17.50 | 11/11 |
| 40 child items | 33.74 | 24.68 | 11/11 |
| Fractional number | 21.77 | 17.66 | 11/11 |
| Truncated JSON | 22.42 | 18.12 | 11/11 |

The five-round component run measured 642 lower medians than PHP out of 647 HttpFoundation operations and the separate EventDispatcher run measured 23 out of 23. HttpFoundation cases without a measured gain were `alternating paths`, `inputInitial`, `bodyNoArray`, `limit reset 2`, `limit reset 4`. The empty body exception (`bodyNoArray`) precedes compact decoding. It measured 476.6 ns against 465.6 ns in the full run and 451.0 ns against 472.5 ns in the dedicated comparison. The component performance requirement remains open.

## Request data methods

Ordinary startup binds `getContent()`, `preferSafeContent()` and `getClientIps()` through the extension. The [PHP trait](../src/Symfony/Component/HttpFoundation/Internal/RequestDataMethods.php) supplies the same signatures without the extension, with an earlier extension, during preload and when loading the module temporarily. Reflection can report a different origin, file, line, order or comment indentation.

- Zend passes the validated `asResource` flag and current content to the [body reader](src/http_foundation/request/body/direct.rs). A completed read or an exception ends the operation. PHP retains the replaceable input wrapper and assigns its result in Request scope. The next call retries a failed input read.
- The [preference lookup](src/http_foundation/request/state.rs) follows the current reference. Both boolean values are valid cache hits. An uninitialized property still needs the transport and header checks.
- The [address reader](src/http_foundation/request/network/direct.rs) returns a fresh list. An empty server bag can return `[null]` without a hash lookup. The scoped path retains the existing proxy and subclass behavior.

[Six additional tests](tests/RequestDataMethodsTest.php) cover signatures, stream identity, references, lazy initialization, subclass scope and later mutations. All 54 assertions passed against the pinned source, PHP adapter and native build. A private build with three incorrect branches failed four tests. The [JIT probe](integration/request-data.php) checks 4,096 iterations, including a failed input read followed by a successful retry and a cached read.

Each CLI and FPM configuration compared 16,384 sequences against pinned PHP, the PHP adapter and both extension versions. Each FPM worker served 64 requests with 256 sequences per request and 128 garbage collection checks. The results agreed with and without preload. CLI also covered OPcache disabled, enabled and tracing JIT.

### Request data measurements

The [Linux run before this change](https://github.com/taciclei/symfony/actions/runs/50450028716/job/155666104522) at `4f0c6214ce` measured 629 lower native medians out of 647. The header map improved to 197.3 ns from 218.4 ns in PHP. Body strings, binary data, returning stream handles and missing addresses still cost more than PHP.

The table reports median nanoseconds per operation on macOS ARM64 with PHP 8.5.6 and CLI OPcache. Eleven rounds alternated the order of the three builds, with 5,500 iterations of each workload per round.

| Operation | Pinned PHP | Extension at `4f0c6214ce` | Direct methods |
| --- | ---: | ---: | ---: |
| String body | 58.1 | 53.0 | 38.7 |
| Binary body | 58.3 | 52.4 | 38.4 |
| Read stream | 163.9 | 143.0 | 123.2 |
| Return stream | 70.8 | 66.4 | 51.6 |
| Cached true | 41.3 | 39.3 | 34.3 |
| Cached false | 41.7 | 39.2 | 34.4 |
| First preference on new request | 5779.3 | 2201.8 | 2225.9 |
| Client list | 192.3 | 113.5 | 98.1 |
| Missing remote address | 155.1 | 105.7 | 86.9 |
| Nested JSON array result | 537.4 | 503.9 | 578.6 |

The targeted comparison measured 91 lower medians than PHP across 92 workloads. Initial preference checks improved over PHP but took slightly longer than the previous extension. Nested JSON took longer in this comparison. The separate five-round run measured 502.9 ns for that decode against 580.5 ns for PHP. The full run found 643 lower medians across 647 cases. Alternating paths, initial input construction and resets with one or two limiters still missed the strict target.

## Native request readers

Thirteen existing Request methods now enter the extension directly during normal startup. [RequestReadMethods](../src/Symfony/Component/HttpFoundation/Internal/RequestReadMethods.php) supplies the same signatures for PHP, temporary modules and OPcache preload. Reflection can report a different method origin, source file, order or doc comment indentation.

- [Method checks](src/http_foundation/request/method.rs) share the same Rust classification for the internal entry points and the callback reader. `getRealMethod()` always consults the server. An intended method can be reused by an inherited predicate only when the class still has the original property and getter. Zend can copy an internal method entry during inheritance, so the bridge checks its declaring scope and handler.
- [Cached values](src/http_foundation/request/state.rs) are borrowed from the current request on every read. Empty paths and empty lists are valid hits. The scope of the PHP class handles path preparation, assignments to references, lazy initialization and hooks. A suspended preparation can resume after another write. Exceptions from the return type check name the public getter.
- [Content negotiation](src/http_foundation/request/format/accept.rs) selects the header by a typed variant and shares the parser with the existing PHP helper. Only a verified null property on a concrete Request accepts a directly computed list. Custom bags, complex header syntax and observable PHP calls use the scoped reader.

### Reader verification

[Ten extra cases](tests/RequestReadMethodsTest.php) cover method overrides, assignment order, class changes, suspension, references, return errors and reinitialization. They pass with 64 assertions on pinned Symfony, PHP and the release extension. In an isolated build, omitting PUT from the idempotent methods failed the class-switching test and the [JIT probe](integration/request-readers.php).

Local comparisons covered 265 public and protected method signatures across 15 classes. Each of three CLI configurations (OPcache disabled, enabled and tracing JIT) matched pinned PHP for 13,125 weak and 13,107 strict argument events and 1,024 request sequences. Private FPM workers matched 64 requests of 256 sequences per mode with normal startup and preload. The PHP reference ran without preload.

### Reader measurements

Run the new cases alongside the existing method, path, negotiation and format scenarios.

```sh
python3 rust/tools/benchmark-http-foundation.py --request-readers --request-methods --request-paths --request-negotiation --request-formats
```

The three-way comparison alternated process order over 11 rounds of 35,000 operations on macOS arm64 with PHP 8.5.6 and CLI OPcache. Each call checked its result. Times are medians in nanoseconds.

| Case | Pinned PHP | Previous extension (fca0c15e0d) | Current extension |
| --- | ---: | ---: | ---: |
| `methodCached` | 46.4 | 46.5 | 37.6 |
| `methodIdempotent` | 62.9 | 58.5 | 39.2 |
| `methodReal` | 88.4 | 66.4 | 53.5 |
| `pathCached` | 46.1 | 46.0 | 40.8 |
| `baseCached` | 42.7 | 42.6 | 36.9 |
| `languagesCached` | 87.2 | 87.2 | 76.6 |
| `languagesEmpty` | 50.1 | 49.6 | 39.9 |
| `readerInheritedMethod` | 51.8 | 51.4 | 44.1 |
| `readerInheritedExact` | 84.2 | 190.2 | 47.6 |
| `readerInheritedIdempotent` | 69.0 | 147.1 | 41.8 |
| `readerInheritedCacheable` | 63.7 | 145.0 | 41.6 |
| `readerTypes` | 60.3 | 59.8 | 57.5 |
| `readerFirstAccess` | 20246.8 | 3187.2 | 3121.4 |

The extension had lower medians than pinned PHP in 29 of 29 request workloads and than the previous extension in 29 of 29. A separate seven-round run at 10,000 operations per round recorded lower extension medians in 29 of these 29 workloads and 161 of 162 cases overall. The seven-round comparison against PHP measured no gain for `virtual expression`.

The full five-round run at 3,000 operations per round retained the previous 597 cases and added 20. The extension had lower medians in 613 of 617 cases, including 20 of the 20 additions. The component performance gate remains open.

Cases without a measured gain in this run were `virtual expression`, `inputInitial`, `limit reset 1`, `limit reset 2`.

## HTTP method override configuration

FrameworkBundle calls [Request::setAllowedHttpMethodOverride()](../src/Symfony/Component/HttpFoundation/Request.php) at boot. The default is null. The [native check](src/http_foundation/request/method.rs) accepts null and empty lists without creating arrays or a closure. It compares string bytes directly and visits every value before making a decision. Integers, booleans and null cannot spell a forbidden method. Objects, nested arrays and other conversions still go through PHP, even after an earlier match. PHP keeps the original keys and references and publishes the list only after validation.

[Four tests](tests/RequestOverrideListTest.php) cover reentry, conversion errors, references and failed writes. Forcing every decision to succeed failed four original cases and three new tests. The complete HttpFoundation suite matched on 2,425 tests, 4,657 assertions and 14 existing skips. A separate comparison of 4,096 lists matched results, warnings, callbacks and exceptions, including tracing JIT and debug PHP. The existing [worker checks](integration/request-method.php) passed for 104 requests across four processes with and without preload.

### Override list measurements

Run `python3 rust/tools/benchmark-http-foundation.py --request-override-list --request-methods --rounds 31 --iterations 16384` with the release extension. On macOS arm64, PHP 8.5.6 and CLI OPcache, all 61 cases had lower native medians. The eleven [configuration cases](benchmarks/request-override-list.php) took 23.36% to 85.68% less time than PHP at `42c5c3beed`. In a separate alternating comparison against the previous extension at `e52a337bae`, they took 80.65% to 91.95% less time. These are repeated setter calls. Full kernel startup also includes class loading, cached service creation and bundle initialization.

| List | PHP ns | Rust ns | Time saved |
| --- | ---: | ---: | ---: |
| Default | 93.7 | 31.9 | 65.97% |
| Empty | 94.1 | 35.4 | 62.40% |
| One | 124.4 | 36.6 | 70.55% |
| Three | 176.1 | 40.0 | 77.30% |
| 64 strings | 1,172.8 | 167.9 | 85.68% |
| Sparse | 147.3 | 64.6 | 56.16% |
| Reference | 163.5 | 39.9 | 75.60% |
| Binary | 192.5 | 42.3 | 78.05% |
| Scalar | 243.4 | 43.7 | 82.05% |
| Invalid | 296.0 | 226.8 | 23.36% |
| Last invalid | 348.5 | 229.3 | 34.21% |

## Request method reads and predicates

An ordinary `Request` can resolve its method directly from the live server map. Rust folds ASCII letters, selects overrides and classifies methods. `getRealMethod()` reads the current server value every time. A hooked `method` property retains Symfony's two reads on a cache hit. On a miss, an ordinary request can publish the final string once. A predicate can populate the same slot on its first call. Only the argument to `isMethod()` is uppercased, so a lowercase string returned by an override remains distinct.

The Zend bridge verifies the exact owner and backed property layout, rejects getters and lazy objects, and checks for a writable protected `?string` before filling a null slot. It resets class and offset metadata per request. A reference can supply a cached string, but assignments through references still run in PHP. Rust borrows the server, header and input maps only while no callback can run. It preserves empty fields, embedded NULs, non-UTF-8 bytes and the difference between a missing parameter and a present null.

On POST the header takes precedence. If parameter overrides apply, the query default must be valid even when the body supplies the result. A disallowed or forbidden override keeps POST. An invalid token, an observable bag or a scalar conversion leaves the cache untouched for the scoped reader. That reader publishes POST before invoking the header callback or raising an exception. Overrides of `strtoupper` and `strspn` in the component namespace retain the PHP call sites.

[MethodReadTest.php](tests/MethodReadTest.php) adds eight cases with 107 assertions. A separate release build that failed to recognize POST broke four cases. The original 535 Request tests passed with 1,239 assertions in each mode. In local differential runs, pinned PHP, the PHP adapter and the extension agreed on 16,384 sequences per configuration under CLI with OPcache off and on and under FPM with 64 requests per worker. The probes included lazy ghosts, proxies, subclasses, live references, failed overrides and 128 garbage collection checks. A separate FPM worker alternated between two class layouts over 64 requests. Both startup loading and `dl()` passed direct, reflected and unpacked calls.

A local routing probe compiled a PHP service container, registered a controller, connected RouterListener to HttpKernel and served 15 requests in sequence. The three backends produced the same JSON, HTTP 400 and HTTP 405 outcomes and left the request stack empty after each request. This probe still used PHP for DI and routing. A separate CLI stress test performed one million resets and reads with OPcache off and another million with it on. After warmup and garbage collection, Zend reported no change in live allocation size in either run.

### Method timings

Run [the comparison](README.md#url-resolution-and-performance) with `--request-methods`. A focused run used PHP 8.5.6 on macOS ARM64, CLI OPcache and fresh processes in alternating order. The table shows median nanoseconds over eleven rounds of 100,000 operations. Each reset includes `setMethod()`. The dispatch sequence resets POST, tests a PUT override, reads the intended method, checks idempotence and cacheability, then reads the real method.

| Operation | PHP `42c5c3beed` | Extension `079894fe4c` | Current extension | Faster rounds against PHP |
| --- | ---: | ---: | ---: | ---: |
| Cached GET | 43.5 | 53.4 | 43.7 | 0/11 |
| Real GET | 82.9 | 235.7 | 62.2 | 11/11 |
| Missing REQUEST_METHOD | 77.2 | 237.3 | 69.5 | 11/11 |
| Real mixed-case method | 91.4 | 237.0 | 79.1 | 11/11 |
| Exact GET | 70.1 | 174.5 | 53.9 | 11/11 |
| Mixed-case argument | 79.2 | 174.8 | 54.8 | 11/11 |
| Different method | 75.4 | 170.2 | 55.0 | 11/11 |
| Binary method | 79.8 | 174.1 | 53.9 | 11/11 |
| Safe GET | 59.3 | 126.2 | 53.6 | 11/11 |
| Unsafe PATCH | 60.9 | 126.9 | 53.6 | 11/11 |
| Idempotent PURGE | 59.1 | 128.4 | 55.4 | 11/11 |
| Non-idempotent PATCH | 60.6 | 128.8 | 54.9 | 11/11 |
| Cacheable QUERY | 59.4 | 128.5 | 55.0 | 11/11 |
| Uncacheable PURGE | 59.3 | 128.5 | 54.4 | 11/11 |
| Reset and read GET | 146.9 | 997.7 | 118.9 | 11/11 |
| Reset and read POST | 248.8 | 1312.8 | 133.2 | 11/11 |
| POST with PUT override | 343.0 | 1425.1 | 182.6 | 11/11 |
| Forbidden HEAD override | 272.7 | 1277.4 | 155.5 | 11/11 |
| First predicate after reset | 164.9 | 1078.9 | 120.4 | 11/11 |
| Dispatch sequence | 605.5 | 2145.4 | 359.4 | 11/11 |

The extension recorded lower medians than pinned PHP in 19 of 20 cases and lower medians than the previous build in 20 of 20. The cached GET path uses the same PHP property reads in both versions. It measured 0.2 ns slower than pinned PHP in the longer run and 0.1 ns faster in the strict run. Treat this as parity. Six alternative cache checks were slower in a separate probe. The combined strict run at seven rounds of 10,000 operations recorded lower medians in 195 of 221 cases, including 20 of these 20. The other 26 cases keep the component performance gate open.

A separate FPM probe reset a prepared request to POST with an allowed PATCH form override, a competing DELETE query default, six method reads or predicates, two attributes and an Accept header. With OPcache enabled the median was 672.0 ns with the extension and 1,081.2 ns with pinned PHP. The extension had a lower median in 6 of six alternating worker pairs. Each worker served one warmup and nine timed requests of 20,000 iterations each. The figures exclude request construction, network time, application routing and rendering.

## Request method and global publication boundary

| Surface | Rust responsibility | Retained PHP or Zend boundary |
| --- | --- | --- |
| getMethod | Cache selection, initial real-method publication, header/parameter precedence, forbidden methods, allow-list checks and ASCII validation | Live property/static reads, virtual bag calls, nested parameter evaluation and typed assignment/return behavior |
| getRealMethod and predicates | ASCII normalization, exact matching and safe/idempotent/cacheable membership | Virtual getMethod/server calls and Zend coercion for non-string real methods |
| Allowed override configuration | Rejection before publishing a forbidden list | Zend array_intersect preserves Stringable comparisons; static assignment and original exception formatting remain PHP |
| normalizeQueryString | Null/empty selection and sorting before encoding | HeaderUtils parseQuery, Zend ksort and RFC3986 query encoding |
| overrideGlobals | Publication sequence, header traversal/name normalization, content-header selection, request_order filtering and merge sequence | Late static normalization, scoped global writes, string conversion and array_merge preserve references and visible intermediate state |

[Direct method reads](#request-method-reads-and-predicates) can fill an ordinary null cache in Zend. Explicit method setters and static flag accessors remain PHP property operations.
An invalid override leaves the original POST method cached, matching subsequent reads.
Allow-list policy is read again after a header callback; it is not cached across reentrant configuration changes.
Binary strings retain their bytes, and only ASCII letters are uppercased or accepted in an override.
The global publisher keeps separate PHP-owned slots for the headers snapshot, copied current row and GET/POST/COOKIE snapshot.
The current row is copied before the preceding row is destroyed; joining the borrowed source bucket instead fails the new reentrant destructor test.
The last row stays alive until after $_REQUEST publication, while the input snapshot is taken before clearing the preceding $_REQUEST value.
Scoped cleanup releases these slots on normal and exceptional exits, preserving partial writes and exception lifetime.
$_FILES remains untouched, and $_REQUEST's intermediate rows remain visible if final merging fails.
The native readers preserve the public and protected Symfony API. The unsafe borrows of Zend slots are scoped to one synchronous read.

## Request network reads

On a concrete `Request`, Rust can read the live server and header bags directly for the client address, HTTPS flag, scheme, port, host, authority, origin and protocol. Zend checks the declaring classes, backing slots, hooks and lazy state. The extension returns the request itself to select the [ordered callbacks](#request-network-and-trust-boundary). That leaves `null` available for a missing address, port or protocol. A subrequest mask, including an explicit null, selects the callbacks. Host restrictions, unusual syntax and PCRE diagnostics retain the existing checks. A port suffix of `:0` selects the default in PHP, whereas `:00` selects port zero.

Rust reads the current trust policy each time. It can reuse existing IPv4 decisions for a packed list of up to 64 rules when all lookups through the first match, or every lookup on a miss, form the end of the live `IpUtils` cache in the same order. Each entry must be a plain boolean. Shared caches, active iterators, missing entries and changes in eviction order use the usual IP checks. Zend resets the class and offset metadata between requests.

The [Rust reader](src/http_foundation/request/network/direct/proxy_cache/recent.rs) walks a simple `X-Forwarded-For` list backwards from the peer's cache entries. It checks each canonical IPv4 address against the immediately preceding entries, returning untrusted addresses in reverse order. When every address is trusted it keeps the leftmost one. Lists over 512 bytes, port suffixes, IPv6 and incomplete matches use Symfony's normalizer. The reader discards all temporary results on fallback.

Rust can populate the per-request cache for these lists, other unambiguous single values in `X-Forwarded-*` and one simple `Forwarded` element. Keys preserve the original NUL separators, raw fields and lookup order. New values go into a separate Zend array. The bridge publishes it only after the whole read succeeds and the Rust borrows have ended. Complex chains and conflicting sources use Symfony's ordered handling, including exceptions and subsequent reads. Existing caches remain visible to PHP and independent across clones.

[NetworkReadTest.php](tests/NetworkReadTest.php) adds nine cases with 100 assertions. An inverted HTTPS decision in a separate build broke two cases. The clone test also caught a write through a shared cache while developing this change. The original Request and IpUtils suites recorded 709 cases, 1,432 assertions and one existing skip in each mode.

Pinned PHP, the PHP adapter and the extension agreed on 16,384 network sequences per configuration under CLI with OPcache off and on and under FPM with 64 requests per worker. Comparisons included both cache contents, changed trust rules, lazy objects and malformed input. A separate worker alternated between two class layouts over 64 requests. A CLI probe created and cloned 100,000 requests per OPcache mode, changed the forwarded host of each clone and verified the original cache. After warmup and garbage collection, Zend reported no change in live allocation size. The routing probe also reproduced all 15 responses and errors through HttpKernel with a PHP service container.

### Multiple proxy rules and forwarded addresses

The [`privateRanges` benchmark](benchmarks/component-calls.php) configures the private ranges once before timing. Each iteration creates a request with two forwarded addresses and calls `getClientIps()`. The request cache starts empty while the `IpUtils` cache is warm. The expected result is one public address.

On macOS ARM64 with PHP 8.5.6 and CLI OPcache, 18 rounds rotated the order of three fresh processes. Each process timed 1,000 requests after warmup. The medians below include request creation.

| Implementation | Median ns per request | Rounds won by the new extension |
| --- | ---: | ---: |
| PHP `42c5c3beed` | 8,126.0 | 18/18 |
| Extension at `94de6afd28` | 11,703.1 | 18/18 |
| Extension at `c5f6990d99` | 2,671.5 | — |

The median fell by 67.12% against pinned PHP and 77.17% against the previous extension. The [standard report](PERFORMANCE.md#foundation-calls) measures the branch's PHP adapter separately over 11 rounds.

Seven Rust tests cover cache order, early matches, partial lookups, address order and fallback. The 90 existing network and IP tests passed with 286 assertions on the extension under PHP 8.5.6 with tracing JIT off and on, and under debug PHP 8.5.14. With tracing JIT on and the extension absent, `NetworkReadTest::testLazyBagsInitializeInOrderAndCanInstallHostRestrictions` failed on both pinned and branch PHP 8.5.6. Both passed with JIT off.

### Repeated reads behind a proxy

A framework reads the origin, base URL and client address several times per request. Behind a trusted proxy most forwarded headers are absent, and `Request` caches an empty list for each of them. The [proxy reader](src/http_foundation/request/network/direct/proxy_cache.rs) now:

- keeps the HTTPS flag and the host while it answers one read, since no PHP code runs in between;
- returns the peer as the client when no address was forwarded, instead of asking PHP again;
- reads and validates `X-Forwarded-Prefix` for `getBaseUrl()`. Headers over 512 bytes, bytes outside ASCII and changed PCRE limits stay in PHP, which is decided before any other work;
- answers [`RequestContext::fromRequest()`](ROUTING.md#request-context) with one trust check and one list per header.

The lists stored in the request are the same as before, in the same order. The [added tests](tests/ProxyRequestContextTest.php) and [fallback tests](tests/NetworkFallbackTest.php) run on both backends and on pinned PHP. A local comparison of 300,000 random sequences with pinned PHP, including subclasses, header changes, clones and both caches, found no difference with the extension, with tracing JIT or without the extension.

Thousands of instructions per call, with four trusted ranges, `127.0.0.1` as the peer and no forwarded header:

| Call | PHP | Extension before | Extension now |
| --- | ---: | ---: | ---: |
| `RequestContext::fromRequest()` | 132.0 | 28.1 | 12.8 |
| `getSchemeAndHttpHost()` | 72.8 | 11.9 | 7.0 |
| `getUri()` | 94.0 | 24.4 | 16.1 |
| `getBaseUrl()` | 10.7 | 6.4 | 3.5 |
| `getClientIp()` | 13.3 | 15.7 | 4.6 |
| `getBaseUrl()` with a prefix | 13.2 | 8.4 | 4.5 |

An IPv6 peer still uses the PHP checks and gains nothing here.

### Network timings

Add `--request-network` to [the comparison](README.md#url-resolution-and-performance). The focused run used PHP 8.5.6 on macOS ARM64 with CLI OPcache and fresh processes in alternating order. Values are median nanoseconds per operation over eleven rounds of 40,000 iterations. Every iteration checks its result.

- `network*` measures 21 reads or groups of reads without configured proxies.
- `proxy*` measures 11 cases with a configured rule after warmup, including an untrusted peer.
- The seven `new*` cases start with an empty per-request cache. The first five include cloning a fresh request and the last two include construction. The IP decision cache is warm. These timings do not cover the first IP check in a fresh process.

| Benchmark | PHP `42c5c3beed` | Extension `19b1cd59ea` | Current extension | Faster rounds against PHP |
| --- | ---: | ---: | ---: | ---: |
| `networkTrusted` | 100.0 | 627.0 | 71.4 | 11/11 |
| `networkLocal` | 123.4 | 771.1 | 70.6 | 11/11 |
| `networkClient` | 187.0 | 93.5 | 81.9 | 11/11 |
| `networkClients` | 189.3 | 1184.5 | 108.9 | 11/11 |
| `networkMissingIp` | 150.1 | 1036.0 | 102.8 | 11/11 |
| `networkSecure` | 164.0 | 996.7 | 83.2 | 11/11 |
| `networkOff` | 163.4 | 1003.2 | 83.6 | 11/11 |
| `networkHttp` | 184.7 | 1439.4 | 88.9 | 11/11 |
| `networkHttps` | 183.0 | 1281.6 | 95.5 | 11/11 |
| `networkProtocol` | 148.6 | 968.9 | 83.2 | 11/11 |
| `networkMissingProtocol` | 132.7 | 970.2 | 77.2 | 11/11 |
| `networkServerPort` | 360.1 | 2255.8 | 91.3 | 11/11 |
| `networkMissingPort` | 295.1 | 1965.7 | 86.0 | 11/11 |
| `networkPort` | 504.1 | 3237.2 | 110.5 | 11/11 |
| `networkCustomPort` | 342.2 | 2044.2 | 97.1 | 11/11 |
| `networkIpv6` | 350.2 | 2059.4 | 98.6 | 11/11 |
| `networkHttpHost` | 1145.6 | 5280.0 | 136.3 | 11/11 |
| `networkCustomHost` | 1015.9 | 4374.9 | 204.8 | 11/11 |
| `networkIpv6Host` | 989.4 | 6801.3 | 245.5 | 11/11 |
| `networkOrigin` | 1353.0 | 433.7 | 176.1 | 11/11 |
| `networkSpoof` | 1561.9 | 8610.9 | 392.2 | 11/11 |
| `proxyTrusted` | 356.6 | 3064.7 | 100.7 | 11/11 |
| `proxyClient` | 797.3 | 5208.1 | 342.0 | 11/11 |
| `proxyClients` | 770.5 | 5085.8 | 347.3 | 11/11 |
| `proxySecure` | 746.5 | 4891.8 | 277.6 | 11/11 |
| `proxyScheme` | 773.5 | 5181.5 | 292.8 | 11/11 |
| `proxyPort` | 819.9 | 5294.4 | 288.4 | 11/11 |
| `proxyHost` | 980.9 | 6798.8 | 382.4 | 11/11 |
| `proxyHttpHost` | 2662.2 | 18274.4 | 761.7 | 11/11 |
| `proxyOrigin` | 3468.9 | 23697.8 | 763.2 | 11/11 |
| `proxyForwarded` | 3613.9 | 24169.4 | 807.7 | 11/11 |
| `proxyUntrusted` | 3255.4 | 27686.2 | 425.3 | 11/11 |
| `newProxyScheme` | 1920.8 | 7512.3 | 1041.0 | 11/11 |
| `newProxyClient` | 2838.8 | 13688.9 | 1124.0 | 11/11 |
| `newProxyOrigin` | 5748.2 | 29521.5 | 1758.5 | 11/11 |
| `newForwarded` | 16513.4 | 62335.4 | 2108.9 | 11/11 |
| `newUntrusted` | 3611.5 | 25163.8 | 833.8 | 11/11 |
| `newScheme` | 2581.7 | 8217.6 | 1627.4 | 11/11 |
| `newProxyHeader` | 6848.9 | 30182.2 | 2348.1 | 11/11 |

The focused run recorded lower medians than pinned PHP in 39 of 39 cases and lower medians than the previous build in 39 of 39. The combined strict run at seven rounds of 10,000 operations recorded lower medians in 237 of 260 cases, including 39 of these 39. The other 23 cases keep the component performance gate open.

A separate FPM probe read origin, client address, host, scheme, HTTPS, port, route, Accept and method on a prepared request behind a trusted proxy. With OPcache enabled the median for all nine reads was 2,682.6 ns with the extension and 8,418.1 ns with pinned PHP. The extension had a lower median in 6 of six alternating worker pairs. Each worker served one warmup and nine timed requests of 20,000 iterations each.

## Request network and trust boundary

| Surface | Rust responsibility | Retained PHP or Zend boundary |
| --- | --- | --- |
| setTrustedProxies | The selector remains available to older adapters | The current setter performs the complete operation in PHP, including reference updates and publication before the mask |
| isFromTrustedProxy and local subrequests | Loopback/mask selection, short circuiting and configured-proxy selection | Live server calls, integer conversion and IpUtils CIDR matching |
| getTrustedValues | Cache selection, header traversal, forwarded port synthesis, strict reconciliation, failure state and cache publication | HeaderUtils split/combine, live header/static reads, original exception formatting and PHP-owned cache |
| Client addresses | Ordered normalization, invalid/trusted removal, reversal and first-trusted fallback | Zend filter_var and IpUtils retain IPv4/IPv6/CIDR semantics |
| HTTPS, ports, scheme and host | Trust precedence, ASCII normalization, byte-level port parsing, defaults, validation and failure-state decisions | Virtual calls, scalar trimming/integer conversion, PCRE port stripping, loose port comparison, typed returns and deprecation emission |
| Host validity and configuration | Host validation selection, literal/regexp classification, ordered publication and recursive pattern splitting | Zend IP validation and PCRE preserve the original syntax, backreferences, modifiers, warnings and suppressed compile probes |
| Protocol version | Trusted Via selection and fallback | PCRE capture extraction and virtual server/header reads |

Persistent configuration and caches stay in PHP properties visible to Zend.
Direct static accessors and getClientIp's array-offset return remain PHP operations.
The native path retains the original cache key, including its global header mask before subrequest policy is selected.
A conflict throws on the first read, then publishes the same safe fallback on later reads.
Header and server callbacks remain virtual and execute in their original order; getPort repeats the trust check when the first candidate is absent.
Proxy sentinels change only their first matching entry; PRIVATE_SUBNETS takes precedence over private_ranges even if the lowercase token occurs earlier.
Assignments retain referenced input entries and publish the proxy list before its header mask, including reentrant destructors.
Host conversion releases its temporary before reading host trust configuration.
Pattern conversion publishes the formatted list and literals incrementally, retaining the previous compiled patterns if conversion throws.
The shared host validator also serves URI creation.
IpUtils and HeaderUtils are implemented at the boundaries recorded in their slices below.
The [direct reads](#request-network-reads) use a synchronous Zend call to compare IP keys. PHP retains ownership of both caches.

### Proxy configuration cost

The current setter uses the original PHP operations directly. Removing eight callbacks keeps the destructor in the [expected call stack](tests/RequestProxyBoundaryTest.php#L46). It still observes the new list and the previous mask. [Current measurements](#request-compatibility-measurements) include the full setter. The [Rust selector](src/http_foundation/request/proxy.rs) remains callable by previous versions of the adapter.

#### Previous proxy adapters

The following medians measure only `Request::setTrustedProxies()`. [Raw samples](performance/request-proxy-configuration.csv) cover 15 rounds on PHP 8.5.6 NTS, macOS arm64, with CLI OPcache enabled and JIT off. Each round rotated the order of the pinned PHP source (`42c5c3beed`), the restored adapter with the previous extension (`6d6b6bdbe4`) and the new extension (`36253d38b0`). Each process warmed up with 500 calls and timed 30,000 calls per input. The list and mask matched after each timed run.

| Input | PHP ns | Previous ns | Current ns | Time saved vs previous | Current time / PHP |
| --- | ---: | ---: | ---: | ---: | ---: |
| Empty list | 62.8 | 1,363.0 | 652.2 | 52.2% | 10.4× |
| One address | 74.9 | 1,380.4 | 661.7 | 52.1% | 8.8× |
| `private_ranges` | 111.1 | 1,621.0 | 884.3 | 45.4% | 8.0× |
| `REMOTE_ADDR` | 133.4 | 1,622.6 | 944.5 | 41.8% | 7.1× |
| Remote and both range markers | 191.9 | 1,701.5 | 1,216.3 | 28.5% | 6.3× |

The scan reduced time in all five cases. Both historical versions were slower than pinned PHP in every case. The public call benchmark for `privateRanges` times the subsequent request and client address lookup separately.

## Request path and query reads

[The Rust path reader](src/http_foundation/request/path/direct.rs) reads ordinary origin-form targets directly from the live server bag. PHP publishes the fragment-free URI through `ServerBag::set()` before assigning the protected request cache. A cold base URL read checks the script inputs first, asks PHP to publish the URI, then reads the current values again. No borrowed slot survives that call.

- The direct base reader accepts matching ASCII script names on Unix or an empty script pair. It returns an empty base for an authority-like prefix, including a slash followed by optional tabs or line breaks and another slash or backslash. Encoded prefixes, backtracking, IIS rewriting, custom PCRE limits and previous PCRE errors stay with the general reader.
- The extension removes the query and strips the real base by byte length. It keeps escaped bytes, duplicate slashes and invalid UTF-8. When computing a relative URL for an absolute target, the reader reuses the cached path. Subclasses retain their virtual getter. A relative input needs no path lookup.
- [Query normalization](src/http_foundation/request/path/query.rs) decodes keys before stable sorting. Repeated scalar keys use the last value. Repeated `[]` keys keep insertion order. Values are decoded only for fields that survive. The encoder writes RFC 3986 escapes with uppercase hex digits.
- This reader accepts at most 48 pairs and 8,192 input bytes. Keys must start with an ASCII letter. PHP handles numeric keys, nested arrays, mixed scalar and list assignments, raw NUL bytes, incompatible input settings and larger inputs. The bridge checks the active parser, the configured PHP limits and HeaderUtils availability. A first autoload still runs in PHP.
- Zend checks backed fields on the exact Request and ServerBag classes. It rechecks function bindings when the function table changes. Lazy objects, observed calls, custom readers and late static normalization keep their scoped dispatch. No query result is cached across server mutations.

### Path and query checks

[PathReadTest.php](tests/PathReadTest.php) adds 28 cases and 334 assertions per backend. Changing the native encoder to lowercase hexadecimal in a separate build triggered five failures. The release build passed all 535 original Request cases and 1,239 assertions, with the original test tree unchanged.

Local differential checks compared the pinned PHP classes, the PHP adapters and the release extension.

- All 65,536 generated query strings matched byte for byte. Fourteen separate INI configurations covered input limits, separators, filtering, encoding translation and PCRE settings. The first HeaderUtils autoload and the observed calls to namespaced `parse_str`, `http_build_query`, `urldecode` and `filter_var` also matched.
- All 16,384 path sequences agreed with CLI OPcache off and on and in a reused FPM worker over 64 requests per backend. The checks covered getter order, server aliases, rewrites, encoded separators and hostile prefixes. Weak references cleared in all 128 collections per configuration.
- Fifteen routed controller responses or errors agreed in both CLI modes using a compiled PHP service container. The controller read the normalized URI, path, directory, query and a relative URL.
- One FPM worker handled 64 alternating property layouts. Startup and dynamic module loading both passed. The three entry points matched their stubs. A 100,000-iteration loop retained zero additional bytes reported by `memory_get_usage()` after collection in both CLI modes.

### Path and query timings

Add `--request-paths` to [the comparison](README.md#url-resolution-and-performance). These local medians use PHP 8.5.6 on Apple Silicon with CLI OPcache. Each of eleven rounds used 30,000 calls per operation and checked the result of every call. The previous binary and adapter are from `e77d31f723`. Values are nanoseconds per call.

| Case | Pinned PHP | Previous extension | Current extension | Faster than PHP |
| --- | ---: | ---: | ---: | ---: |
| `pathCached` | 43.5 | 43.7 | 43.6 | 6/11 |
| `baseCached` | 40.6 | 40.2 | 40.7 | 4/11 |
| `baseScript` | 129.6 | 90.4 | 90.1 | 11/11 |
| `basePlain` | 125.4 | 86.3 | 85.9 | 11/11 |
| `uriPlain` | 1829.2 | 891.2 | 570.4 | 11/11 |
| `uriPort` | 2824.2 | 4027.2 | 748.2 | 11/11 |
| `uriScript` | 2480.2 | 3883.4 | 722.0 | 11/11 |
| `uriEscaped` | 3281.8 | 4784.7 | 846.8 | 11/11 |
| `uriForPath` | 1721.1 | 444.8 | 441.0 | 11/11 |
| `uriForScript` | 1355.0 | 484.8 | 479.1 | 11/11 |
| `relativeSame` | 78.6 | 122.0 | 64.6 | 11/11 |
| `relativePeer` | 364.8 | 153.7 | 96.5 | 11/11 |
| `relativeParent` | 364.5 | 162.4 | 105.0 | 11/11 |
| `relativeOutside` | 372.9 | 163.8 | 106.2 | 11/11 |
| `relativeColon` | 417.4 | 165.2 | 107.0 | 11/11 |
| `relativePassthrough` | 57.9 | 61.9 | 50.4 | 11/11 |
| `queryEmpty` | 94.7 | 335.9 | 55.5 | 11/11 |
| `querySingle` | 678.6 | 2379.6 | 141.1 | 11/11 |
| `querySorted` | 1033.7 | 3005.5 | 159.3 | 11/11 |
| `queryList` | 1554.9 | 3891.5 | 275.8 | 11/11 |
| `queryNormalize` | 1020.0 | 2968.2 | 184.5 | 11/11 |
| `queryRepeat` | 1227.4 | 3063.9 | 159.2 | 11/11 |
| `queryFlag` | 492.3 | 1985.2 | 110.5 | 11/11 |
| `newScriptPath` | 3267.1 | 7011.7 | 1647.9 | 11/11 |
| `newScriptBase` | 3382.9 | 7582.3 | 1839.6 | 11/11 |
| `newScriptUri` | 5961.9 | 11255.0 | 2541.0 | 11/11 |
| `newPlainPath` | 1872.8 | 4741.7 | 1409.5 | 11/11 |
| `newPlainUri` | 4345.5 | 8295.5 | 2330.6 | 11/11 |

The extension was faster in each of the 11 rounds for 26 of 28 cases. The two unchanged PHP cache controls (`pathCached` and `baseCached`) each differed from pinned PHP by 0.1 ns in the focused run.
The strict seven-round run at 10,000 calls per operation measured lower extension medians in 323 of 349 cases, including 26 of the 28 additional cases. The performance gate remains open. Cases without a measured gain were `stack empty`, `missing`, `one attribute`, `virtual attribute`, `virtual expression`, `target create`, `sessionAbsent`, `sessionPresent`, `sessionLazy`, `pathCached`, `baseCached`, `methodCached`, `parameterValue`, `parameterDefault`, `parameterNull`, `parameterReference`, `serverValue`, `serverPresent`, `inputMap`, `stackMain0`, `stackMain32`, `popEmpty`, `stackCreateEmpty`, `map 1`, `virtual 1`, `virtual 2`.

In a separate FPM measurement, each iteration constructed a request, assembled its normalized URI, read the base path and generated a relative URL. The median was 3,120.9 ns with the extension and 7,354.4 ns with pinned PHP. The extension had a lower median in all six alternating worker pairs. Each worker served one warmup and nine timed requests of 10,000 iterations each. Timings exclude transport and controller execution.

## Request path and URI assembly boundary

| Surface | Rust responsibility | Retained PHP or Zend boundary |
| --- | --- | --- |
| prepareRequestUri and IIS state | Source selection, repeated reads, fragment/query policy and publication sequence | Virtual bag calls, loose empty-string comparison, parse_url, mixed-value concatenation and typed returns |
| prepareBaseUrl | Script precedence, backtracking, segment boundaries and rewrite selection | Platform basename/dirname, scalar coercion, PCRE host-prefix rejection and scoped private/virtual calls |
| getBaseUrl and encoded prefixes | Proxy-prefix selection, byte comparison, token selection and concatenation | The private real-base cache, rawurldecode and PCRE validation/tokenization with original limits and error state |
| prepareBasePath and preparePathInfo | Base selection, query removal, separator normalization and prefix stripping | Virtual/protected methods, platform path codecs and PHP cache assignment |
| getRelativeUriForPath | Byte-segment comparison, parent traversal and browser ambiguity guards | Cached paths on plain requests and a virtual getPathInfo call for overrides |
| URI, query and userinfo assembly | Call ordering, null/empty distinctions, reference consumption and byte concatenation | Late static query normalization, virtual getters and PHP type boundaries |

The four cached path accessors keep their direct null-coalescing property operations in PHP, including protected overrides and hooks.
IIS state is published before consuming its server marker; URI publication failures leave earlier removals visible and do not populate the request URI cache.
Backtracking retains mixed server values until after the request URI read, preserving Stringable/destructor lifetime.
URI assembly consumes a returned reference after the next operand has been evaluated, then snapshots the intermediate concatenation before the following call.
The general reader delegates platform basename/dirname, parse_url and rawurldecode to Zend.
PCRE tokenization and validation retain configured limits and preg_last_error state.
The new PCRE regressions also correct the preceding host implementation: native byte checks bypassed configured PCRE failures, so host port stripping and hostname matching again use the original engine operations.
This preserves the original null-result diagnostic from strtolower when port stripping fails.
No existing test or fixture is changed, and no public/protected Symfony API or unsafe Rust operation is added.

## Reference environment

The integration runtime locks PHPUnit 13.3.6 with `~13.3.0`.
It supports the exception assertion methods used by the unchanged HttpKernel tests without the abstract-class Group deprecation introduced by later PHPUnit releases.
No test, attribute, PHPUnit configuration or deprecation setting was changed to hide a diagnostic.
DBAL 4.6.0 and Predis 2.4.1 remain the original PHP dependencies added during reference preparation.

The runner starts a private single-node Redis cluster with all slots assigned, loopback ports, a temporary directory and persistence disabled.
Redis, RedisArray, RedisCluster, Predis and Predis cluster session cases run against that instance.
The selected client port is at most 32767 because RedisArray 6.3.0 parses it through a signed short.
A RedisArray write/read/delete probe now checks client connectivity before either suite and logs the isolated endpoint.
The server is stopped on both successful and exceptional exits; existing Redis services and global PHP configuration are untouched.
Native subprocesses inherit the extension through temporary INI files.

```sh
composer install --working-dir=rust/integration-runtime --no-interaction
python3 rust/tools/test-http-foundation.py --extension rust/target/release/libsymfony_rust.so
```

Use `.dylib` on macOS and `--php` for a specific binary.
Install matching PHP development headers, the Redis and Memcached PHP extensions, redis-server 7 or newer and redis-cli.
Isolated modules can be loaded with `--redis-extension /absolute/path/to/redis.so` and `--memcached-extension /absolute/path/to/memcached.so` without editing php.ini.
The runner also requires curl, fileinfo, pdo_sqlite, session and sockets.
CI installs Redis 6.3.0, igbinary, memcached and mongodb PHP extensions.
A MongoDB 8.0 service is pinned by image digest, waits for a health check and provides its assigned loopback port through MONGODB_URI.
A local run with the mongodb extension must likewise supply a dedicated MongoDB test service through MONGODB_URI.
The MongoDB fixtures write to their fixed test database and collection; use an isolated service.

## Verification

The complete original HttpFoundation XML suite reports 2,423 tests and 4,626 assertions in each backend on macOS ARM64 with PHP 8.5.6, PHPUnit 13.3.6, Redis 6.3.0 and Memcached 3.4.0.
Twenty-six optional cases are skipped locally: 12 MongoDB, 11 Relay, one igbinary, one FrankenPHP early-hints case and one alternate IPv6 build case.
These are inventoried by exact test identity and missing capability in `http-foundation-skips.json`; they are not counted as passing tests.
The runner rejects new or missing skips, empty reports, duplicate identities, failures, truncated totals and unaccounted class-level skips.
Six additional Python tests exercise those report checks.
No suite filters or exclusions are used.

Three new ParameterBag boundary files add 40 cases and 86 assertions per backend.
Native stack markers distinguish actual native execution from an unused loaded extension.
Disabling PHP-to-Rust routing fails 15 boundary cases; treating null as missing fails the lookup case; replacing typed flag assignment with plain insertion fails both reference tests.
The return-by-reference conversion cases fail before their native dereferencing fix.
Implementation mutations were restored before the full checks; no test was edited for negative verification.
InputBag adds 24 cases and 55 assertions in a new file; all preceding ParameterBag tests remain unchanged.
The preceding InputBag source fails ten native-path assertions.
Independent implementation mutations break self-sentinel handling, set validation and explicit array-flag validation; each is rejected by the new cases.
Header bags add two new files with 20 cases and 58 assertions per backend, including virtual calls, native stack markers, property hooks, binary keys, references, partial cookie writes, exception identity and destructor reentry.
The preceding implementation fails 15 native-path assertions.
Independent mutations to normalization, conservative cache defaults and cookie removal are rejected before restoring the implementation.
After restoring the implementation, the combined supplemental suite passes 794 cases and 2,110 assertions per backend.
ServerBag and FileBag add 14 cases and 33 assertions in two new files.
Disabling their native routing fails five cases; independent mutations to no-file status, list filtering and Digest publication each fail their corresponding boundary case.
A reentrant authorization destructor exposes premature release in the initial native implementation and passes after extending its owned lifetime.
Request construction adds nine cases and 39 assertions in a new file.
The preceding implementation fails four native-path assertions; mutations to initialization order, replacement selection and format inheritance are rejected.
The self-removing factory cleanup case fails before the native release-order fix.
URI creation adds 23 cases and 93 assertions in a new file.
The preceding implementation fails nine native-path assertions.
Independent mutations to scheme validation, query replacement precedence and PATCH body selection are rejected, then restored before the complete gates.
An initial by-value server capture fails nine new cases; capturing the live variable by reference fixes them.
An additional deterministic comparison of 3,000 URI/method/parameter combinations reports no PHP/native differences.
Globals/body handling adds 33 cases and 131 assertions in two new files.
The preceding implementation fails 15 native-path assertions; independent mutations to resource validation, form selection and content ownership are rejected.
A fourth mutation excludes PUT parsing and is rejected by a real FPM form request.
The private FPM gate sends 34 body requests per backend and autoload mode in addition to the original 30 lifecycle requests.
It checks method case sensitivity, form methods, multipart file bytes/metadata, JSON bigint/error/empty behavior, parse failure fallback, a 70,000-byte field across FastCGI records, repeated string/resource reads, native stack markers and worker reuse.
Form-urlencoded parsing preserves the raw body in this PHP runtime; multipart parsing consumes it. Both behaviors are asserted explicitly.
Methods and global publication add 35 cases and 89 assertions in two new files.
The preceding implementation fails 11 native-path assertions.
Independent mutations to forbidden-method rejection, query sorting and snapshot selection are rejected; reversing request-order traversal is rejected by the FPM gate.
The current-row destructor regression fails before the copied-row join fix and passes afterwards.
The FPM gate adds 13 method/publication requests per backend and autoload mode to the preceding 30 lifecycle and 34 body requests.
It checks header/parameter precedence, policy disabling, invalid/forbidden methods, cache-after-error behavior, GP/PG/CGP orders, configuration fallback, repeated groups, numeric-key merging, normalized query strings, untouched files and native stack markers.
Network/trust adds 47 cases and 107 assertions in three new files.
The preceding implementation fails 25 native-path assertions.
Mutations to IP order, conflict reconciliation and host validation are rejected; the FPM gate rejects repeated conflict exceptions instead of safe recovery.
Retaining the pre-normalized host until function exit fails the new destructor-driven trust configuration case.
The eight new FPM requests per backend and autoload mode check trust masks, IPv6 forwarding, conflict recovery, host allow lists, native path markers and request isolation in the same worker.
The network stage brought each worker to 85 requests per backend and autoload mode.
A deterministic comparison of 4,013 host/header combinations, including binary strings and malformed addresses, reports identical results and diagnostics across backends.
Path preparation and URI assembly add 42 cases and 102 assertions; the three PCRE regressions add seven assertions.
Native path selection, IIS consumption, partial writes, encoded/binary paths, references, callback order and temporary ownership are covered in three new files.
The preceding PHP routing fails 28 native-path assertions; restoring the preceding native hostname code fails all three PCRE regressions.
Mutations to relative guards, segment boundaries, fragment removal, backtracking ownership and reference consumption are rejected.
The FPM gate rejects disabling trusted-prefix validation.
Eight new path requests bring each backend/worker/autoload mode to 93 requests and exercise encoded script paths, rewrites, IIS state, safe/unsafe proxy prefixes, original-path fallback and absolute request URIs.
A deterministic comparison of 5,000 path/server/header combinations reports identical values and diagnostics across backends.
The complete EventDispatcher, DependencyInjection and HttpKernel suites and normal/authoritative CLI/private FPM checks are rerun with the same release extension.
All 8,825 original protected files and all previously committed supplemental tests and fixtures remain unchanged.

## Accept lists

The [Rust parser](src/http_foundation/request/format/accept.rs) keeps up to 32 simple entries from a field of at most 1,024 bytes on the stack. It compares quality in thousandths. Each duplicate replaces both the quality and position of the earlier entry. A stable sort preserves this order for equal weights. Language and preference reads share this short parser.

For Accept, Accept-Charset and Accept-Encoding, the [media parameter parser](src/http_foundation/request/format/accept/media.rs) also handles up to 128 entries and 8,192 bytes. It scans quoted delimiters and escapes, lowercases and sorts attribute names, and canonicalizes values before duplicate resolution. It borrows plain tokens and builds an owned key when parameters require one. Unrecognized syntax, unsupported quality values, numeric parameter names and larger inputs still use the full PHP parser. No partial result is published.

[Zend](src/zend_bridge.c) reuses an existing interned string when available, otherwise it copies the token into request memory. A local probe read 30,000 distinct generated types. The OPcache interned string count stayed constant after the first 10,000. The original autoload order, observer checks and PCRE settings still govern eligibility.

The [20 additional cases](tests/RequestAcceptListTest.php) make 167 assertions in each backend. An isolated build with reversed quality order failed the replacement case. The [JIT probe](integration/accept-list.php) checks 4,096 iterations per mode. A separate local comparison agreed with pinned PHP on 16,384 sequences per configuration under CLI, OPcache, tracing JIT and reused FPM workers with and without preload. All 8,192 additional generated fields agreed, including 5,554 that produced a direct native result. PHP 8.5.14 debug passed 198 focused tests and 543 assertions in both preload modes.

With the binding checks in place, the following macOS arm64 medians use PHP 8.5.6, CLI OPcache and 11 alternating rounds of 7,500 calls per operation. Times are in nanoseconds. The last column compares the corrected build with pinned PHP.

| Case | Pinned PHP | Extension at `db9796ceb6` | With binding checks | Rounds faster than PHP |
| --- | ---: | ---: | ---: | ---: |
| `readerCharsets` | 52.2 | 43.2 | 44.3 | 11/11 |
| `readerEncodings` | 60.8 | 48.1 | 49.0 | 11/11 |
| `readerTypes` | 58.4 | 48.2 | 48.2 | 11/11 |
| `acceptValues` | 7,011.6 | 949.4 | 978.1 | 11/11 |
| `acceptCharsets` | 4,984.3 | 850.6 | 870.2 | 11/11 |
| `acceptEncodings` | 6,993.9 | 910.9 | 933.0 | 11/11 |

The four request groups measured 95 lower medians than PHP out of 95. The separate comparison of extended lists measured 20 out of 20. Compared with the preceding extension, the first content type read on a clone took 28.7 ns more. The cached result rounded to the same median. The measurements below describe the preceding parser change.

### Accept list measurements

Eleven rounds on macOS arm64 with PHP 8.5.6 and OPcache alternated the order of pinned PHP, the preceding extension and the new extension. The [request readers](benchmarks/request-readers.php), [format](benchmarks/request-formats.php), negotiation and locale cases used 7,500 calls per operation. Separate PHP compatibility checks overlapped some of these rounds. A second local comparison ran 1,200 calls per case using generated names and weights. It measured first access on a clone and cached access separately. Values are median nanoseconds per operation.

| Case | Pinned PHP | Extension at `f98e26b1c8` | New extension | Rounds faster than previous |
| --- | ---: | ---: | ---: | ---: |
| `readerCharsets` | 52.2 | 45.0 | 43.4 | 8/11 |
| `readerEncodings` | 62.8 | 56.1 | 47.7 | 11/11 |
| `readerTypes` | 60.3 | 57.1 | 48.0 | 10/11 |
| `readerFirstAccess` | 20,424.7 | 2,884.8 | 2,817.9 | 8/11 |
| `acceptValues` | 7,064.9 | 1,018.5 | 952.1 | 11/11 |
| `acceptCharsets` | 5,049.7 | 912.7 | 852.0 | 10/11 |
| `acceptEncodings` | 7,103.6 | 969.6 | 906.8 | 11/11 |
| `acceptWildcard` | 8,101.3 | 1,016.0 | 948.7 | 11/11 |
| `dynamic-first-32` | 75,803.6 | 5,135.2 | 4,751.4 | 11/11 |
| `dynamic-first-33` | 77,399.5 | 308,325.0 | 8,281.9 | 11/11 |
| `dynamic-cached-32` | 248.6 | 246.5 | 245.1 | 7/11 |
| `dynamic-cached-33` | 249.2 | 244.8 | 245.9 | 3/11 |
| `other-quoted` | 6,296.8 | 22,286.3 | 1,118.3 | 11/11 |
| `other-duplicate` | 6,054.0 | 22,493.7 | 908.5 | 11/11 |

The four existing groups recorded 94 lower medians than PHP out of 95, with `suffixNull` the exception. All eight targeted reads were faster than the preceding extension. The additional comparison recorded 20 out of 20 lower medians than PHP and 14 out of 20 lower than the preceding build. The 33-entry case previously went through the full PHP parser. The new implementation uses the same canonical ordering for that list and for parameterized items.

The separate full component comparison recorded 639 lower medians than PHP out of 647 HttpFoundation cases, 23 out of 23 for EventDispatcher and 4 out of four JSON controller workloads. The strict performance check remains open. The HttpFoundation cases without a gain in the local run were `virtual attribute`, `bodyNoArray`, `suffixNull`, `readerAlternatingPaths`, `limit reset 1`, `limit reset 4`, `limit reset 16`, `limit reset 64`.

### Accept function bindings

PHP resolves an unqualified function name when execution first reaches that call. A function declared later in the HttpFoundation namespace can affect a new reader even if another reader has used the global implementation. This also applies when a complex field sends a later call back to PHP.

The [Rust parser](src/http_foundation/request/format/accept.rs) records only the operations a successful public read reached. One byte tracks the shared scanner, items, attributes, parameters and quoted values. A second byte distinguishes the three Request list readers. [Zend](src/zend_bridge.c) clears both bytes with the request. Direct calls to the parser helper leave the public readers unchanged. PHP resolves the remaining functions at their first use. [AcceptHeader](../src/Symfony/Component/HttpFoundation/AcceptHeader.php) delays the join decision until there are parameters to render.

The [isolated probe](integration/accept-functions.php) installs several namespace functions together. It checks declarations before reading, after parsing plain items, after a native read and before a later fallback. All four cases failed against the preceding build. The CI script runs them for both backends with and without preloading. The existing list probe and original Symfony tests are unchanged.

A local comparison against the pinned component checked the result and callback counts in 197 cases. Eleven individual functions at three declaration points with OPcache off and on accounted for 66 cases. The preceding extension differed in 32 of them. The other comparisons covered 33 preloaded cases and 98 combinations of fourteen functions with seven field histories. In each FPM configuration a single worker alternated the four phases for 64 requests. All results agreed with the pinned component.

### Accept headers in the application

`AcceptHeader::fromString()` and `AcceptHeader::get()` used to run in PHP when an application called them itself. Rust now [creates and searches the items](src/http_foundation/request/format/accept/items.rs). The items are the usual `AcceptHeaderItem` objects.

These cases stay with PHP:

- names that start with a digit or a sign, empty fields, bytes that are not ASCII and control characters;
- a quality with an unusual spelling, such as `.5` or `2`;
- more than 128 items or 8,192 bytes;
- a search in items of another class, or with attributes that the application changed to uppercase names.

A local comparison of 1,200,000 random headers found the same items, order, searches and text. The [tests](tests/HttpFormsTest.php) run on both backends.

## Request MIME and preference reads

`Request::getFormat()` scans the current PHP registry in Rust when the table has no holes, its keys are strings and each row is packed. It tracks the last exact and canonical matches separately. An exact alias wins even if a later row matches the value without parameters. The scan borrows the table for one call. Zend retains the winning key, including interned strings, so a later `setFormat()` can replace the original row safely. No reverse index can go stale when applications edit a referenced row.

`getMimeType()` and `getMimeTypes()` use Zend's numeric key rules and retain references inside the returned array. A missing first offset, an overridden initializer, a non-array row or an unsupported layout can invoke the [scoped operations](#request-formats-and-negotiation-boundary). These preserve PHP warnings, offset hooks, late static binding and return coercions. Rust resolves structured suffixes from the original PHP constant. Trimming and subtype fallback operate on bytes, including embedded NULs.

The [native request format methods](#native-request-format-methods) read a cached preference directly from its validated slot. The PHP adapter handles the same case during preloading. On a miss, the bridge checks the typed slots, attribute bag and live registry. Rust resolves a plain route value or scans the prepared list of acceptable types in order. Only unaliased null cache slots receive the final strings. Virtual calls, falsey formats, typed references and invalid inputs retain the original incremental assignment path. A caller's default never becomes the cached format. The upstream `initialize()` clears the request format and acceptable types while retaining the preferred format.

The [Accept list readers](#accept-lists) handle simple ranges, duplicate values and common media parameters even when PHP has not loaded the original parser classes. Lazy or customized bags retain PHP dispatch.

[FormatReadTest.php](tests/FormatReadTest.php) adds 16 cases with 73 assertions. Reversing exact and canonical precedence in a separate build broke the live alias test. The complete Request suite passed with 535 tests and 1,239 assertions in each mode. Local comparisons of pinned PHP, the PHP adapter and the extension agreed on these checks.

- 16,384 sequences per configuration under CLI with OPcache off and on and under FPM with 64 requests per worker. Each configuration included 128 garbage collection checks.
- 8,192 generated Accept lists and 15 routed controller responses or errors through HttpKernel using a PHP container.
- The same nine HttpFoundation classes loaded in the same order on the first request. The second request triggered no additional HttpFoundation autoload.

A separate FPM worker alternated between two class layouts for 64 requests. Direct, reflected and unpacked calls passed with startup loading and `dl()`. A CLI stress probe created and cloned 100,000 requests per OPcache mode, replaced a dynamic alias on every iteration and checked the retained preference. Zend reported no change in live allocation size after warmup and garbage collection.

### Format timings

Add `--request-formats` to [the comparison](README.md#url-resolution-and-performance). The focused run used PHP 8.5.6 on macOS ARM64 with CLI OPcache and fresh processes in alternating order. Values are median nanoseconds per operation over eleven rounds of 40,000 iterations. Every iteration checks its result. The registry includes three application aliases. `preferredNewAccept` clones a request with a prepared Accept list. `preferredParseAccept` includes parsing the list. `formatExchange` reads Content-Type, preferred format and the MIME type for the JSON API alias.

| Benchmark | PHP `42c5c3beed` | Extension `5d3d6858bf` | Current extension | Faster rounds against PHP |
| --- | ---: | ---: | ---: | ---: |
| `mimeJson` | 75.9 | 537.6 | 58.3 | 11/11 |
| `mimeUnknown` | 61.7 | 439.8 | 53.4 | 11/11 |
| `mimeRegistered` | 74.4 | 537.2 | 57.2 | 11/11 |
| `mimeList` | 68.1 | 391.9 | 64.5 | 11/11 |
| `mimeEmpty` | 54.2 | 376.4 | 48.8 | 11/11 |
| `formatJson` | 486.6 | 2987.4 | 159.6 | 11/11 |
| `formatJsonApi` | 470.4 | 3011.8 | 160.3 | 11/11 |
| `formatCanonical` | 738.6 | 3868.7 | 177.7 | 11/11 |
| `formatLastAlias` | 479.6 | 2990.0 | 159.1 | 11/11 |
| `formatExact` | 734.1 | 3858.3 | 175.4 | 11/11 |
| `formatUnknown` | 517.6 | 3163.0 | 151.2 | 11/11 |
| `formatNull` | 419.4 | 2984.5 | 158.2 | 11/11 |
| `formatUnknownSuffix` | 656.7 | 3241.6 | 176.4 | 11/11 |
| `formatSuffix` | 806.4 | 4088.5 | 184.3 | 11/11 |
| `formatSubtype` | 628.8 | 3224.9 | 175.5 | 11/11 |
| `formatBinary` | 626.8 | 3209.5 | 171.1 | 11/11 |
| `suffixJson` | 104.1 | 128.9 | 62.5 | 10/11 |
| `suffixParams` | 136.0 | 167.3 | 62.7 | 11/11 |
| `suffixAbsent` | 74.9 | 75.4 | 55.6 | 11/11 |
| `suffixOther` | 56.5 | 68.3 | 49.4 | 11/11 |
| `suffixNull` | 35.6 | 56.4 | 34.2 | 11/11 |
| `formatContentJson` | 853.2 | 3939.9 | 250.3 | 11/11 |
| `formatContentProblem` | 597.5 | 3103.7 | 237.0 | 11/11 |
| `formatContentMissing` | 570.4 | 3061.5 | 217.1 | 11/11 |
| `preferredRoute` | 51.4 | 416.9 | 50.7 | 11/11 |
| `preferredAccept` | 51.4 | 420.4 | 50.6 | 10/11 |
| `preferredUnknown` | 657.8 | 4023.8 | 163.2 | 11/11 |
| `preferredMissing` | 123.7 | 600.1 | 71.9 | 11/11 |
| `preferredNewRoute` | 744.4 | 1371.4 | 699.9 | 11/11 |
| `preferredNewAccept` | 1795.1 | 8040.5 | 887.4 | 11/11 |
| `preferredParseAccept` | 7862.5 | 32934.0 | 2396.7 | 11/11 |
| `acceptValues` | 6691.9 | 24943.2 | 999.8 | 11/11 |
| `acceptCharsets` | 4770.9 | 17204.4 | 901.1 | 11/11 |
| `acceptEncodings` | 6722.9 | 25326.7 | 957.9 | 11/11 |
| `acceptWildcard` | 7681.4 | 28635.0 | 1003.6 | 11/11 |
| `formatExchange` | 977.4 | 4983.0 | 350.1 | 11/11 |

The focused run recorded lower medians than pinned PHP in 36 of 36 cases and lower medians than the previous build in 36 of 36. The null suffix guard and cached preference are short PHP operations. Treat sub-nanosecond differences as parity. The combined strict run at seven rounds of 10,000 operations recorded lower medians in 271 of 296 cases, including 36 of these 36. The remaining 25 cases keep the component performance gate open. This includes `parameterValue` (57.09 ns against 55.52 ns for pinned PHP) and `stackMain2` (50.77 ns against 50.63 ns), both within 0.3 ns of parity in the preceding run. Neither implementation changed in this slice.

A separate FPM probe constructed a POST request, chose the preferred format, resolved Content-Type and the corresponding MIME alias, read the acceptable types and encodings and checked the cached preference. With OPcache enabled the median was 4,029.4 ns with the extension and 16,663.5 ns with pinned PHP. The extension had a lower median in 6 of six alternating worker pairs. Each worker served one warmup and nine timed requests of 10,000 iterations each. The timing excludes transport and controller execution.

## Request language and cache preferences

[The language reader](src/http_foundation/request/language/direct.rs) shares the simple Accept parser with MIME negotiation. It handles up to 32 entries and 1,024 bytes, orders by quality with stable ties and preserves the first numeric key after normalization. The direct path publishes the list only into a plain null property. Cached reads stay in PHP.

[Locale matching](src/http_foundation/request/language/locale.rs) compares ASCII language, script and region fields. It tries the full locale, script, region and language in that order. The first available locale breaks ties within a combination. For example, `zh-Hant-TW` selects `zh_Hant_CN` ahead of `zh_TW` even if the region appears first in the available list. Direct selection accepts up to 32 preferred and 64 available locales in dense lists. Complex fields, coercions, sparse keys, references, hooks and overrides retain the general Symfony path.

The safe-content check resolves HTTPS, including trusted proxies, before reading `Prefer`. A literal `safe` key counts even at zero quality. The no-cache check reads the live directive map before consulting the first `Pragma` field. An ordinary `HeaderBag` can initialize a single simple `Cache-Control` field with the other headers and then invoke its existing parser. Repeated spellings, quoted or escaped values and observable writes keep ordered replay.

[36 additional cases](tests/NegotiationReadTest.php) cover 249 assertions per backend. Reversing script and region priority fails the Chinese locale case. Local comparisons also matched the pinned component for 65,536 locale lists, 16,384 generated language headers and 16,384 preference sequences. The last set ran in CLI with OPcache off and on and in a reused FPM worker. A compiled PHP container and HttpKernel returned matching results on 15 routes and error paths.

### Local negotiation measurements

The [28 comparisons](benchmarks/request-negotiation.php) include XMLHttpRequest and ETag reads as controls. Each cell reports the median nanoseconds per call across eleven rounds of 15,000 calls with PHP 8.5.6 and CLI OPcache enabled. The last column counts rounds below the pinned PHP time. The previous build is `01686ced65`.

| Case | Pinned PHP | Previous extension | Current extension | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| `languagesCached` | 81.9 | 460.5 | 81.2 | 9/11 |
| `languagesEmpty` | 47.4 | 430.1 | 46.7 | 9/11 |
| `languageFirst` | 75.5 | 901.1 | 60.9 | 11/11 |
| `languageAbsent` | 71.6 | 905.4 | 56.1 | 11/11 |
| `languageMatch` | 3371.9 | 7586.6 | 175.0 | 11/11 |
| `languageParent` | 3738.0 | 8293.0 | 182.9 | 11/11 |
| `languageRegion` | 3491.6 | 7689.5 | 176.6 | 11/11 |
| `languageFallback` | 3798.9 | 8089.8 | 180.9 | 11/11 |
| `languageDefault` | 932.8 | 2843.9 | 139.8 | 11/11 |
| `languageScript` | 3502.4 | 7745.4 | 192.4 | 11/11 |
| `languageScriptRegion` | 3121.8 | 6996.1 | 177.2 | 11/11 |
| `languageNewEmpty` | 1988.9 | 5259.8 | 1082.3 | 11/11 |
| `languageNewList` | 11982.6 | 43919.2 | 2644.6 | 11/11 |
| `languageNewScript` | 8569.8 | 29973.4 | 1677.4 | 11/11 |
| `languageNewChoice` | 15646.2 | 51388.5 | 2730.4 | 11/11 |
| `languageNewDuplicate` | 6793.0 | 23602.9 | 1599.2 | 11/11 |
| `languageNewIana` | 5378.5 | 17880.0 | 1548.7 | 11/11 |
| `noCacheEmpty` | 148.2 | 552.8 | 63.2 | 11/11 |
| `noCacheDirective` | 68.3 | 392.2 | 57.7 | 11/11 |
| `noCachePragma` | 156.3 | 560.2 | 79.1 | 11/11 |
| `safeCached` | 40.5 | 408.6 | 38.9 | 11/11 |
| `safePlainCached` | 40.7 | 406.5 | 39.0 | 10/11 |
| `safeNew` | 5588.5 | 20764.9 | 2241.7 | 11/11 |
| `safeNewPlain` | 1184.8 | 1628.3 | 1103.9 | 11/11 |
| `xmlHttpEmpty` | 133.5 | 91.9 | 90.8 | 11/11 |
| `xmlHttpHeader` | 140.3 | 93.4 | 91.9 | 11/11 |
| `etagsEmpty` | 154.8 | 119.2 | 118.5 | 11/11 |
| `etagsPresent` | 263.0 | 228.3 | 222.2 | 11/11 |

The focused run recorded lower medians than pinned PHP in 28 of 28 cases and lower medians than the previous build in 28 of 28. The strict seven-round run at 10,000 calls per operation measured lower medians in 350 of 377 cases, including 28 of the 28 new cases. The component performance gate remains open.

In a separate FPM measurement, each iteration constructed a secure request, selected a locale, read the cached list and checked safe content and cache directives. The median was 3,011.4 ns with the extension and 15,434.0 ns with pinned PHP. The extension had a lower median in 6 of six alternating worker pairs. Each worker served one warmup and nine timed requests of 10,000 iterations each. Timings exclude transport and controller execution.

## Request entity tags

[`Request::getETags()`](../src/Symfony/Component/HttpFoundation/Request.php) and [`Response::isNotModified()`](src/http_foundation/response/conditional.rs) now use one [Rust iterator](src/http_foundation/request/entity_tags.rs). Only the first header line is read. Whitespace touching a comma belongs to the separator. Other leading and trailing spaces survive. Even a quoted comma splits a tag. The request returns a fresh PHP list. The response can stop at the first match without building that list. An empty list still permits the date comparison.

The direct read requires ordinary Request and HeaderBag storage, standard PCRE state and an ASCII line of at most 512 bytes without a vertical tab. PHP handles custom accessors, prior PCRE errors, nonstandard limits and unusual input. [New boundary tests](tests/RequestEntityTagsTest.php) cover these decisions. The [JIT probe](integration/request-entity-tags.php) checks lazy requests and early and late namespace overrides with and without preload.

On PHP 8.5.6 with CLI OPcache on macOS arm64, 31 alternating rounds of 8,192 iterations compared the two affected workloads with the pinned PHP source. Times are median nanoseconds per operation. Positive values mean less elapsed time. The extension recorded a lower median in 98 of the 98 cases including 30 standard controls.

| Case | PHP | Extension | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| `etagsEmpty` | 165.4 | 105.6 | +36.15% | 31/31 |
| `etagsPresent` | 279.3 | 183.7 | +34.21% | 31/31 |
| `policyConditionalHit` | 2,398.0 | 1,008.6 | +57.94% | 31/31 |
| `policyConditionalMiss` | 944.2 | 337.8 | +64.23% | 31/31 |
| `policyNoValidatorMatch` | 673.3 | 134.7 | +79.99% | 31/31 |
| `policyNewConditional` | 3,685.0 | 1,744.1 | +52.67% | 31/31 |

A separate run paired the preceding [extension and PHP source](https://github.com/taciclei/symfony/commit/de2bc5a25a568f45d21309240b4d31db588b06d8) with this implementation over 21 alternating rounds of 8,192 iterations. The empty case reads a missing header. The populated case reads three tags including a weak validator.

| Case | Previous extension | New extension | Time saved | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| `etagsEmpty` | 126.0 | 108.7 | +13.70% | 21/21 |
| `etagsPresent` | 235.6 | 188.6 | +19.96% | 21/21 |

Run `python3 rust/tools/benchmark-http-foundation.py --extension "$extension" --request-negotiation --cache-policies --rounds 31 --iterations 8192 --report-only` for the focused PHP comparison. See the [full component series](PERFORMANCE.md#http-foundation) for the separate routine measurements and raw samples.

## Request formats and negotiation boundary

| Surface | Rust responsibility | Retained PHP or Zend boundary |
| --- | --- | --- |
| MIME registration and lookup | Initialization selection, strict membership, last-alias precedence, canonical media type trimming, suffix and subtype fallback | Late-static initialization, scoped registry/offset reads and typed-reference writes, in_array diagnostics for invalid rows |
| Preferred format | Request-format precedence, falsey-cache handling, ordered Accept traversal and incremental cache writes | Virtual overrides with original arguments, private PHP cache and typed return |
| Locale components and combinations | ASCII normalization, grandfathered-language handling, script/region casing, joining and duplicate removal with original numeric keys | Original PCRE pattern, limits and error state; private PHP method scope and scalar parameter coercion |
| Language preferences | Cache selection, ordered item traversal, exact/prefix matching and fallback | AcceptHeader parsing, scoped property reads/appends, array_unique coercion, array_map/unpacking semantics and explicit local ownership |
| Charsets, encodings and media types | Ordered key extraction and numeric-to-string selection | AcceptHeader parsing, Zend string conversion and the original property cache expression |
| Safe content and no-cache | Cache/transport checks and short-circuit sequencing | Virtual isSecure/header calls, AcceptHeader parsing, loose Pragma comparison and scoped cache assignment |

All persistent formats and preference caches remain in PHP properties.
AcceptHeader and AcceptHeaderItem are implemented at the native boundaries described in their slices below.
The [route format reader](#request-and-header-rendering) keeps the cache assignment in PHP. Content-Type delegation and ETag parsing also remain PHP boundaries.
Registry rows retain strict membership and last-match behavior, including falsey numeric aliases and null entries.
Suffix matching is case-sensitive and byte-preserving; canonical trimming uses PHP's exact whitespace set.
Preferred format retains partial cache writes if a later override throws.
Language deduplication retains gaps in numeric keys, and prefix matching requires an underscore boundary.
The available-locale array is replaced before combinations are read, preserving Stringable destructor changes to referenced language entries.
PHP array mapping and unpacking retain scalar coercion and unknown-named-argument errors.
Hooked language properties keep the empty cache after a failed indirect append.
As in the original Request, initialize resets parsed Accept lists but retains the safe-content preference.
The [direct readers](#request-mime-and-preference-reads) borrow Zend buckets only during the synchronous lookup. The public and protected Symfony API stays unchanged.

The slice adds 62 cases and 166 assertions in three new files; the combined supplemental suite now has 550 cases and 1,453 assertions per backend.
Disabling the new Request routing fails 26 native-path assertions.
Independent mutations to exact/canonical precedence, suffix selection, language prefix boundaries, combination keys and transport policy fail their corresponding cases.
Retaining the old locale input through matching fails the destructor/reference case.
Removing exact language matches is rejected by the real FPM gate.
Eight additional FPM requests bring each backend/worker/autoload mode to 101 requests, including static registry isolation, custom and suffix formats, sparse language keys, quality order and cached preferences.
A deterministic comparison of 3,000 locale/media-type combinations, including binary strings, reports identical serialized results across backends.
All earlier tests and fixtures remain unchanged.

## Request and header rendering

[Header rendering](src/http_foundation/headers/render.rs) sorts borrowed names without reordering the live PHP array. The longest name sets the width, even for an empty row. Repeated values reuse the padded label. The direct path accepts up to 256 fields with ASCII names beginning with a letter, each up to 1,024 bytes. Numeric names, complex conversions and live response cookies use the general reader. An ordinary `HeaderBag` can also take a packed list of strings or nulls directly when `array_values()` would preserve the list and its next index.

[Cookie rendering](src/http_foundation/request/render/cookies.rs) preserves scalar interpolation, including the empty strings produced by null and false. Each array value contributes its own RFC 3986 query with semicolon separators. Null leaves disappear. A completely empty array still produces a cookie entry. Traversal has depth, size and entry limits. Floats, object conversions and custom iterators keep PHP behavior.

[The request renderer](src/http_foundation/request/render/direct.rs) reads the current headers, protocol and cookies on each call. The direct path requires string caches for the method, request URI and content. First use keeps the getter order, including publishing the fragment-free URI to the server bag. When a body needs `php://input`, Rust selects the read and PHP opens the current wrapper and assigns the result once. An overridden getter or cookie conversion keeps the general rendering sequence below.

The route format reader shares the `_format` lookup with preferred-format selection. The [native method](#native-request-format-methods) can fill a plain null slot from a string. PHP performs the coalescing assignment and its type checks for other values, references and hooks. An absent format keeps the next read live. For a plain request the native locale setter updates the PHP property and Rust selects whether to activate it. With `intl` loaded, PHP calls its native `Locale::setDefault()` directly. PHP still handles hooks, references and user-defined replacements of `Locale`.

[36 additional cases](tests/RenderReadTest.php) cover 157 assertions per backend. Adding one extra space to the padded header label failed 21 of them. The original Request, HeaderBag and ResponseHeaderBag suites passed with 640 cases and 1,476 assertions per backend. Local comparisons with pinned PHP matched for 65,536 generated header and cookie combinations and for 16,384 request sequences in CLI with OPcache off and on and in a reused FPM worker. A second worker alternated class layouts across 64 requests. A compiled PHP container and HttpKernel returned matching results on 15 controller and error paths.

### Local rendering measurements

The [28 comparisons](benchmarks/request-render.php) distinguish initial construction from repeated reads. Each cell reports the median nanoseconds per operation across eleven rounds of 15,000 calls with PHP 8.5.6 and CLI OPcache enabled. The last column counts rounds below pinned PHP. The previous build is `158c12ee5d`.

| Case | Pinned PHP | Previous extension | Current extension | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| `renderHeadersEmpty` | 78.3 | 149.9 | 69.3 | 11/11 |
| `renderHeader` | 342.3 | 1311.7 | 200.6 | 11/11 |
| `renderHeaders` | 735.1 | 2971.2 | 332.2 | 11/11 |
| `renderRepeated` | 732.6 | 2685.7 | 280.4 | 11/11 |
| `renderSorted` | 6264.8 | 24225.4 | 969.1 | 11/11 |
| `renderNewRepeated` | 1000.8 | 4474.5 | 472.4 | 11/11 |
| `renderNewSorted` | 9643.9 | 25599.9 | 2027.0 | 11/11 |
| `renderEmpty` | 470.3 | 1851.3 | 149.8 | 11/11 |
| `renderBody` | 1159.8 | 4892.2 | 248.1 | 11/11 |
| `renderBinary` | 475.4 | 1860.2 | 155.2 | 11/11 |
| `renderLarge` | 826.0 | 2490.8 | 611.9 | 11/11 |
| `renderScalarCookies` | 791.5 | 2807.4 | 183.9 | 11/11 |
| `renderListCookie` | 761.2 | 2571.4 | 374.0 | 11/11 |
| `renderNestedCookie` | 753.1 | 2526.7 | 278.6 | 11/11 |
| `renderMixedCookies` | 1015.2 | 3546.9 | 218.4 | 11/11 |
| `renderEmptyCookie` | 691.9 | 2361.4 | 190.5 | 11/11 |
| `renderNewEmpty` | 2050.7 | 3238.4 | 1596.4 | 11/11 |
| `renderNewBody` | 3435.6 | 6644.0 | 2215.7 | 11/11 |
| `renderNewList` | 2378.7 | 3967.0 | 2053.9 | 11/11 |
| `renderNewInput` | 2311.1 | 4400.3 | 1840.7 | 11/11 |
| `localeDefault` | 108.0 | 824.8 | 103.1 | 11/11 |
| `localeExplicit` | 104.2 | 397.5 | 97.6 | 11/11 |
| `localePreserved` | 60.7 | 383.5 | 63.5 | 1/11 |
| `localeNew` | 1113.1 | 1914.3 | 1099.2 | 10/11 |
| `routeFormatAbsent` | 77.9 | 88.3 | 68.3 | 11/11 |
| `routeFormatNull` | 77.0 | 88.3 | 66.0 | 11/11 |
| `routeFormatCached` | 46.7 | 47.3 | 47.7 | 2/11 |
| `routeFormatNew` | 1086.7 | 1100.6 | 1059.6 | 11/11 |

The focused run recorded lower medians than pinned PHP in 26 of 28 cases and lower medians than the previous build in 27 of 28. The focused run did not show a gain for `localePreserved`, `routeFormatCached`. The strict seven-round run at 10,000 calls per operation measured lower medians in 374 of 405 cases, including 26 of the 28 new cases. The new cases without a gain were `localePreserved`, `routeFormatCached`. The component performance gate remains open.

In a separate FPM measurement, each iteration constructed a POST request, activated the default locale, read the route format and rendered the request twice with a nested cookie. The median was 3,278.2 ns with the extension and 5,672.7 ns with pinned PHP. The extension had a lower median in 6 of six alternating worker pairs. Each worker served one warmup and nine timed requests of 10,000 iterations each. Timings exclude transport and controller execution.

## Native request locale setters

The Linux runs of `c8167ff3ba` showed that activating a locale without `intl` cost more than the original PHP implementation. A closure crossed the extension boundary even when the class was absent. The [Rust decision](src/http_foundation/request/state.rs) now distinguishes three actions for `Request::setLocale()` and `Request::setDefaultLocale()`.

* Store the string alone when the application has no loaded `Locale` class. Do the same for a default masked by an explicit value, including the empty string. A masked default never probes the class.
* Store and activate through the verified internal `intl` setter. Repeat activation even for an identical string because another request object can change the active locale. PHP can observe the updated request if the setter triggers a warning.
* Use the original Request scope for property hooks, references, lazy objects, custom lookup functions and user-defined classes. Propagate `Error` and suppress only `Exception` during activation.

The [Zend bridge](src/zend_bridge.c) checks the property layout, handles argument coercion and releases replaced strings. PHP callbacks run after Rust returns. The first call binds the appropriate `class_exists` function for this request. A negative probe for `Locale` never triggers autoload and is never cached. A later alias is visible on the next write. The internal setter and property layout caches reset between requests.

At normal startup the extension registers a trait. Preloading, temporary modules and PHP-only processes use [PHP methods](../src/Symfony/Component/HttpFoundation/Internal/RequestLocaleMethods.php). Reflection exposes the trait and the new method order. The extension methods report `isInternal()` and have no PHP source location. In PHP mode the source file and doc comment indentation change. The public and protected signatures match the pinned Symfony sources.

[Seven tests](tests/RequestLocaleDispatchTest.php) add 62 assertions per backend. Reversing explicit precedence in an isolated build caused two failures. The [CI checks](tools/ci-responses.sh) also exercise strict calls and [late and overridden lookups](integration/locale-dispatch.php), including preloading with the tracing JIT.

Local comparisons on macOS arm64 with PHP 8.5.6 matched the pinned sources for 4,872 calls per configuration across weak and strict callers, with and without `intl`. The checks cover direct calls, named and extra arguments, references, conversions, reflection, callbacks, warning order and error locations. Each PHP-FPM run alternated namespace overrides across 64 requests in a single worker. All 16,384 sequences matched per backend, both with and without preloading.

Run `python3 rust/tools/benchmark-http-foundation.py --request-locales --rounds 11 --iterations 46000` from the repository root with the release extension configured as in the [benchmark instructions](README.md). The [11 cases](benchmarks/request-locales.php) below use median nanoseconds per operation with CLI OPcache. Each local run alternated the order of pinned PHP, the previous extension (`c8167ff3ba`) and the new extension. The two PHP builds differ, so compare implementations within each build.

| Operation | PHP | Previous | Rust | PHP with intl | Previous with intl | Rust with intl |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `localeSetDefault` | 87.3 | 320.7 | 44.0 | 98.6 | 93.6 | 72.5 |
| `localeSetExplicit` | 84.5 | 314.1 | 43.7 | 96.3 | 88.2 | 72.2 |
| `localeSetPreserved` | 50.0 | 54.0 | 38.6 | 50.6 | 53.2 | 38.4 |
| `localeChildDefault` | 104.2 | 802.1 | 62.9 | 115.3 | 545.8 | 91.2 |
| `localeChildPreserved` | 65.3 | 419.4 | 56.1 | 64.7 | 414.3 | 55.6 |
| `localeChildExplicit` | 100.2 | 334.2 | 61.2 | 111.3 | 103.5 | 88.9 |
| `localeChangingDefault` | 177.2 | 644.0 | 84.7 | 194.5 | 188.4 | 152.4 |
| `localeChangingExplicit` | 165.7 | 625.2 | 83.2 | 188.4 | 173.4 | 148.5 |
| `localeTwoRequests` | 244.2 | 939.5 | 108.4 | 281.5 | 255.2 | 202.3 |
| `localeClone` | 745.9 | 995.7 | 705.4 | 774.6 | 767.5 | 751.3 |
| `localeNewExplicit` | 1,271.4 | 1,801.2 | 1,162.0 | 1,295.7 | 1,266.7 | 1,220.8 |

The four existing locale operations from [request rendering](benchmarks/request-render.php) were also timed in isolation for 11 rounds of 50,000 calls. The first three numeric columns in each table use PHP without `intl`.

| Operation | PHP | Previous | Rust | PHP with intl | Previous with intl | Rust with intl |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `localeDefault` | 103.6 | 336.8 | 62.8 | 114.9 | 110.6 | 91.0 |
| `localeExplicit` | 100.1 | 329.4 | 61.4 | 111.0 | 103.5 | 88.8 |
| `localePreserved` | 64.6 | 68.6 | 55.0 | 64.1 | 68.2 | 54.7 |
| `localeNew` | 1,172.5 | 1,449.2 | 1,120.8 | 1,179.3 | 1,167.5 | 1,147.3 |

The strict local comparison retained all 544 earlier cases and added 11. Across seven rounds of 10,000 calls the extension had lower medians in 533 of 555 cases, including 15 of 15 locale cases. The command exited with status 1. The following cases still lacked a measured gain.

`factoryRequest`, `inputMap`, `limit reset 1`, `limit reset 4`, `missingRequestSession`, `parameterDefault`, `parameterNull`, `parameterReference`, `parameterValue`, `pathCached`, `policyHasMaxAge`, `policyNoDirective`, `policyRevalidate`, `routeFormatCached`, `serverPresent`, `serverValue`, `sessionAbsent`, `sessionGet`, `sessionLazy`, `sessionPresent`, `target create`, `virtual expression`.

## Request session, locale and rendering boundary

| Surface | Rust responsibility | Retained PHP or Zend boundary |
| --- | --- | --- |
| getSession | Lazy factory selection/invocation, local result ownership, release-before-set sequencing and missing-session selection | Scoped property read, instanceof semantics, virtual setSession with its original type check and SessionNotFoundException |
| hasSession and hasPreviousSession | Short-circuit policy, repeated reads and cookie/session lookup sequencing | Hooked PHP properties, virtual methods and original bag/session implementations |
| Default locale and PHP locale | Write-before-check sequence, explicit-locale precedence and class availability without autoload | Hooked assignments, Locale::setDefault and the original Exception-only catch |
| __toString | Direct Zend iterator traversal driven by Rust, array/scalar cookie selection, cookie header framing, call sequence and byte-preserving assembly | getContent snapshot, scoped current row, PHP interpolation/query codec, sprintf, Stringable casts and finally cleanup |

Session factories are released before the virtual setter runs. The factory result is returned even if an overridden setter stores another session.
The cookie receiver is selected before getSession, and a referenced session name stays live through destruction of a temporary session.
Default locale writes precede reading the current locale. Missing Locale never triggers autoload; Exception is ignored while Error still propagates with preceding writes intact.
Cookie arrays retain RFC 3986 encoding, including an empty array producing an empty but present Cookie header.
Request-line arguments remain references until sprintf consumes them. The body snapshot is taken before cookies and converted after headers.
The last cookie survives body conversion, and explicit PHP cleanup releases the captured content before an exception reaches the caller, including traces that retain arguments.
All stored state remains PHP-owned. The [direct renderer](#request-and-header-rendering) borrows PHP values only while callbacks are excluded. The public and protected Symfony API stays unchanged.

### Direct PHP operations retained in Request

The remaining methods contain engine operations or direct delegation, rather than replacement policy loops:

| Methods | Reason |
| --- | --- |
| __construct, setFactory, setSessionFactory | Virtual initialize delegation, first-class callable conversion and property storage |
| __clone | [Rust copy order](#request-bag-cloning), Zend clones and set hooks under the original PHP writingBags guard |
| getTrustedProxies, getTrustedHeaderSet, getTrustedHosts, enableHttpMethodParameterOverride, getHttpMethodParameterOverride, getAllowedHttpMethodOverride | Direct static property reads/writes |
| setSession, setMethod, setRequestFormat | Typed property assignment, method-cache reset and direct bag publication |
| getPathInfo, getBasePath, getBaseUrlReal, getRequestUri, getRequestFormat | Original coalescing/cache expressions preserve property-hook and reference semantics; preparation delegates to native paths |
| getClientIp, getScriptName, getUser, getPassword, getContentTypeFormat | Direct virtual delegation, nested argument evaluation and PHP offset/return checks |
| getDefaultLocale, setLocale, getLocale | Direct property read/assignment/coalescing; locale activation uses the native path |
| getETags | [Rust entity tag parsing](#request-entity-tags) with PHP fallback for PCRE diagnostics and custom headers |
| isXmlHttpRequest | Original loose comparison preserves conversion semantics |
| initializeFormats | The original default data map remains in the late-static PHP property |

Initialization and duplication also retain their property/constructor operations and writingBags guards.
Public/protected declarations, attributes, constants and property hooks remain the PHP compatibility surface.
Request's planned policy slices are implemented at these boundaries. Cookie, AcceptHeader and HeaderUtils have their own slices below. Session storage/handlers still require replacement; full HttpFoundation and application compatibility remain unproven.
Response replacement follows within HttpFoundation.

The slice adds 26 cases and 63 assertions in three new files; the combined supplemental suite has 576 cases and 1,516 assertions per backend.
The preceding Request routing fails seven native-path assertions.
Independent mutations to factory lifetime, session-name reference ownership, cookie receiver order, request-line reference handling and empty cookie framing are rejected.
Removing captured-content cleanup fails the exception/destructor case. Enabling Locale autoload or broadening its catch fails the isolated CLI gate, and the FPM gate rejects ignoring initialized sessions.
Eight new FPM requests bring each backend/worker/autoload mode to 109 requests. NativeSessionStorage persists a counter and the same session id across successful requests and a factory failure/retry; an unrelated or forged cookie does not imply an attached session.
Four isolated CLI scenarios per backend cover an absent Locale, successful activation, ignored Exception and propagating Error, including native stack markers and unchanged autoload behavior.
The original component suites still run with their installed extensions. The isolated Locale scenarios use a separate PHP CLI with the same ABI and no static intl; no existing test is skipped or altered.

## Native cache directives

`HeaderBag` and `ResponseHeaderBag` share [two directive methods](../src/Symfony/Component/HttpFoundation/Internal/CacheControlMethods.php). The declaring method determines which map to read. For example, invoking the parent method through reflection on a response bag reads the raw directives. Calling the override reads the computed directives, including defaults such as `private`. Only property metadata is cached for the current request. The [Zend bridge](src/zend_bridge.c) checks the receiver and reads the current array after converting the key.

The [Rust parameter lookup](src/http_foundation/parameter_bag.rs) preserves numeric and binary keys. A stored null counts as present. The value getter returns null for either a missing key or a stored null. Zend copies a returned value before converting it to the declared PHP type. If `__toString()` throws during that conversion, the public return type error retains the original exception as its cause.

The [response checks](../src/Symfony/Component/HttpFoundation/Internal/ResponseCacheMethods.php) use [CacheFlag](src/http_foundation/response/policy.rs) to test `immutable` or the two revalidation directives. A plain response bag allows a direct check. Hooks, lazy objects and virtual bag methods retain scoped PHP access. The [virtual reader](src/http_foundation/response/cache.rs) selects the headers again before the second check because an override can replace the bag. Both paths short-circuit on a present `must-revalidate` entry.

Build the extension and autoload the PHP files from the same revision. The extension normally supplies the internal methods. Under preloading, the PHP traits select the map in the declaring class and delegate presence checks to Rust when the extension is loaded. Reflection can report a different origin, source location and documentation for a trait method.

### Directive verification

[Nine tests](tests/CacheControlMethodsTest.php) add 47 assertions per backend. An isolated build that ignored `proxy-revalidate` failed three tests and the [JIT probe](integration/cache-directives.php). A separate comparison caught a missing return type error when a string conversion threw. The regression test now checks the identity of the previous exception on both bags.

Local comparisons covered 265 public and protected method signatures across 15 classes. Strict and weak argument probes and 1,840 conversion and lazy-object cases agreed with pinned PHP with OPcache off, on and under the tracing JIT. Private FPM workers agreed on 64 requests of 256 sequences each, both with and without preloading.

### Directive measurements

Run the [new workloads](benchmarks/cache-directives.php) with the existing cache policy cases.

```sh
python3 rust/tools/benchmark-http-foundation.py --cache-policies --cache-directives
```

The three-way comparison alternated process order over 11 rounds of 55,000 operations on macOS arm64 with PHP 8.5.6 and CLI OPcache. Each call checked its result. Times are medians in nanoseconds.

| Case | Pinned PHP | Previous extension (35ae4eb78f) | Current extension |
| --- | ---: | ---: | ---: |
| `rawDirectiveHit` | 54.0 | 181.3 | 45.7 |
| `rawDirectiveMiss` | 46.3 | 183.9 | 39.7 |
| `rawDirectiveString` | 60.4 | 60.6 | 52.5 |
| `computedDirectiveString` | 59.6 | 59.6 | 51.7 |
| `inheritedDirectiveHas` | 54.4 | 56.1 | 48.0 |
| `policyHasMaxAge` | 54.7 | 56.4 | 47.3 |
| `policyNoDirective` | 50.9 | 52.9 | 43.3 |
| `policyImmutable` | 74.0 | 73.2 | 48.4 |
| `policyRevalidate` | 70.3 | 75.3 | 49.6 |
| `responseProxyRevalidate` | 98.2 | 81.3 | 56.6 |

The extension had lower medians than pinned PHP in 20 of 20 directive workloads and than the previous extension in 20 of 20. The separate seven-round run at 10,000 operations per round recorded lower extension medians in 20 of the 20 workloads and 84 of 86 cases overall.

The full five-round run at 3,000 operations per round retained the previous 581 cases and added 16. The extension had lower medians in 589 of 597 cases, including 16 of the 16 additions. The component performance gate remains open.

The cases without a measured gain in this run were `virtual expression`, `inputInitial`, `languagesCached`, `methodCached`, `limit reset 2`, `limit reset 4`, `limit reset 16`, `limit reset 64`.

### Property hooks after tracing JIT warmup

Warming an ordinary bag before a subclass could make the tracing JIT skip a property hook. The [preload trait](../src/Symfony/Component/HttpFoundation/Internal/CacheControlMethods.php) now selects the raw or computed property through a private constant in the declaring class. Parent calls and reflected methods therefore read their own map. The native fallback reads the property before the offset, preserving coalescing for unset properties. A presence check still reads an uninitialized property directly and can throw. The fast path for ordinary bags at startup is unchanged.

The [additional probe](integration/cache-directive-reads.php) warms the call site for 8,192 iterations and then alternates ordinary bags with subclasses. A stored null, a string and an absent key require exactly three getter calls per subclass. The previous implementation failed all eight combinations of map, backend and preload. The new implementation passed each one. Another 280 cases per configuration agreed with the pinned implementation on magic access, exceptions, references and parent calls. PHP 8.5.14 debug builds passed 134 checks with 342 assertions per configuration.

The normal response checks passed all 1,702 tests and 9,612 assertions per backend, with and without preload. A separate run forcing tracing JIT throughout PHPUnit passed both extension runs. On PHP 8.5.6 the same run without the extension still showed property read count differences in the ServerBag and HeaderBag boundary tests. Pinned PHP reproduced both differences.

The [directive benchmark](benchmarks/cache-directives.php) compared pinned PHP, the extension at `80517a678e` and this change on macOS arm64 with PHP 8.5.6 and CLI OPcache. The process order rotated through all six permutations over 24 rounds of 60,000 operations. These are medians in nanoseconds per operation with preload.

| Case | Pinned PHP | Previous extension | Updated extension |
| --- | ---: | ---: | ---: |
| `rawDirectiveHit` | 54.60 | 202.28 | 70.16 |
| `rawDirectiveMiss` | 46.66 | 195.56 | 61.61 |
| `rawDirectiveString` | 60.78 | 80.40 | 70.47 |
| `rawDirectiveFlag` | 54.89 | 72.24 | 63.91 |
| `rawDirectiveAbsent` | 50.25 | 67.28 | 59.52 |
| `rawDirectiveNumeric` | 57.57 | 74.44 | 65.52 |
| `computedDirectiveString` | 60.78 | 78.81 | 69.99 |
| `computedDirectiveFlag` | 50.37 | 66.75 | 61.81 |
| `computedDirectiveAbsent` | 50.88 | 67.28 | 61.56 |
| `inheritedDirectiveHas` | 54.88 | 80.00 | 70.74 |
| `inheritedDirectiveGet` | 60.29 | 79.08 | 70.31 |

With preload, all 11 directive medians decreased by 7.4% to 68.5% compared with the previous extension. The preloaded PHP trait still took 13.8% to 32.0% longer than pinned PHP for these reads. The five response workloads also remain slower than pinned PHP with preload. The performance requirement remains open. At ordinary startup all 16 medians were 13.7% to 42.6% lower than pinned PHP.

## Response cache policies and conditional requests

[Response policy](src/http_foundation/response/policy.rs) reads the live status, cache directives and stored headers. It handles explicit ages, shared lifetime precedence, zero-clamped TTLs, validators, freshness and Vary. A missing lifetime can return null. Cases that need a clock, a conversion with diagnostics or an overridden method keep the corresponding PHP calls. The [HTTP date reader](src/http_foundation/headers/date.rs) checks the fixed GMT form, calendar bounds and weekday. PHP constructs the date object and owns its timezone and error state.

[Directive updates](src/http_foundation/response/directives.rs) apply ordinary options together and render Cache-Control once. Privacy follows Symfony's ordering regardless of input order. The bridge checks the affected rows before publication, separates shared arrays and preserves the header bag's identity. Custom responses, quoted directives, references and unsupported options can still run the ordered PHP path. [Conditional requests](src/http_foundation/response/conditional.rs) use weak ETag comparison and leave the 304 transition to the response. The fast paths also cover ordinary session cookies and default HTML preparation.

The [44 additional tests](tests/CachePolicyTest.php) make 421 assertions per backend. A local build with incorrect cacheable statuses, privacy precedence and ETag comparison failed 15 of them. The restored build passed. Local comparisons with pinned PHP, the PHP adapters and the extension agreed on 40,960 cache operations, 24,576 additional sequences, 16,384 mixed response sequences and the 146,097 days from 1600 through 1999. OPcache was tested both on and off. Reflection matched for 241 methods across nine classes. The same 15 kernel cases and 96 FPM responses matched in all three modes. After warm-up, 100,000 cycles creating, cloning, updating and releasing responses showed no net growth in PHP's reported memory with either startup or dynamic loading.

The [40 comparisons](benchmarks/cache-policies.php) use macOS arm64, PHP 8.5.6, CLI OPcache and release builds. The medians below are nanoseconds per operation over 11 alternating rounds of 15,000 iterations. The previous build is `87e12f1486`. The last column counts rounds faster than pinned PHP.

| Scenario | PHP | Previous | Rust | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| `policyHasMaxAge` | 51.6 | 60.6 | 52.6 | 0/11 |
| `policyHasVary` | 169.8 | 92.7 | 91.2 | 11/11 |
| `policyVary` | 364.6 | 1164.2 | 194.2 | 11/11 |
| `policyNoVary` | 136.8 | 319.6 | 83.4 | 11/11 |
| `policyAge` | 182.3 | 431.0 | 85.8 | 11/11 |
| `policyTtl` | 300.0 | 603.8 | 97.8 | 11/11 |
| `policyNoTtl` | 275.2 | 137.1 | 77.3 | 11/11 |
| `policyFresh` | 313.5 | 743.1 | 93.7 | 11/11 |
| `policyNoFresh` | 297.2 | 265.5 | 76.8 | 11/11 |
| `policyImmutable` | 69.5 | 77.5 | 69.5 | 7/11 |
| `policyPublic` | 261.7 | 955.1 | 87.7 | 11/11 |
| `policyPrivate` | 95.6 | 612.5 | 81.4 | 11/11 |
| `policyValidator` | 186.8 | 321.2 | 73.1 | 11/11 |
| `policyNoValidator` | 327.2 | 512.1 | 75.7 | 11/11 |
| `policyEtag` | 168.4 | 89.1 | 89.1 | 11/11 |
| `policyGetDate` | 1366.8 | 3074.8 | 870.2 | 11/11 |
| `policyLastModified` | 1366.8 | 3074.8 | 870.8 | 11/11 |
| `policySetPrivate` | 2784.9 | 14463.0 | 736.5 | 11/11 |
| `policySetPublic` | 1714.8 | 10808.2 | 737.1 | 11/11 |
| `policySetMaxAge` | 1718.6 | 7206.1 | 779.9 | 11/11 |
| `policySetSharedMaxAge` | 3030.1 | 17973.5 | 782.5 | 11/11 |
| `policySetEtag` | 920.4 | 4010.9 | 825.6 | 11/11 |
| `policySetDate` | 1221.5 | 1099.1 | 1104.4 | 10/11 |
| `policySetOptions` | 4293.4 | 29438.7 | 863.7 | 11/11 |
| `policySetVary` | 998.1 | 3210.3 | 759.1 | 11/11 |
| `policySetNotModified` | 1705.9 | 6869.5 | 948.5 | 11/11 |
| `policyConditionalHit` | 2281.4 | 8251.0 | 945.8 | 11/11 |
| `policyConditionalMiss` | 893.9 | 1336.9 | 312.1 | 11/11 |
| `policyNoValidatorMatch` | 638.6 | 880.1 | 122.1 | 11/11 |
| `policySessionCookie` | 903.1 | 3301.2 | 439.4 | 11/11 |
| `policyDefaultHtml` | 3577.0 | 3866.7 | 1316.7 | 11/11 |
| `policyDefaultJson` | 4082.8 | 2545.8 | 2578.1 | 11/11 |
| `policyNoDirective` | 48.1 | 55.1 | 50.1 | 1/11 |
| `policyRevalidate` | 66.1 | 316.0 | 71.0 | 0/11 |
| `policyExpired` | 301.3 | 608.5 | 96.0 | 11/11 |
| `policyRemoveImmutable` | 1563.0 | 7122.4 | 696.1 | 11/11 |
| `policyNewShared` | 3450.8 | 18228.3 | 994.8 | 11/11 |
| `policyNewPrivate` | 3522.2 | 18479.8 | 1297.9 | 11/11 |
| `policyNewJson` | 7245.9 | 31766.3 | 2948.8 | 11/11 |
| `policyNewConditional` | 3473.8 | 11785.8 | 1646.1 | 11/11 |

A separate experiment compared four implementations of `hasCacheControlDirective()` and the PHP reference in 11 rounds of 500,000 iterations. The direct Rust lookup brought the median for a hit from 60.24 to 52.69 ns and a miss from 55.12 to 49.85 ns. PHP still took 51.74 and 48.05 ns respectively.

The focused run recorded lower medians than pinned PHP in 37 of 40 cases and lower medians than the previous build in 38 of 40 cases. The full strict run of seven rounds of 10,000 iterations recorded lower medians in 437 of 477 cases, including 37 of 40 new cases. Both runs showed slower medians for `policyHasMaxAge`, `policyNoDirective` and `policyRevalidate`. The strict command returned a failure for the remaining 40 cases. The HttpFoundation performance gate stays open.

## Native response status accessors

`Response::getStatusCode()` and `setStatusCode()` join the [status trait](../src/Symfony/Component/HttpFoundation/Internal/ResponseStatus.php). With the persistent extension and no preload, the getter reads the current Zend property. The setter checks the argument types before taking any property addresses, so converting a stringable argument can suspend a fiber. [Rust](src/http_foundation/response/direct.rs) verifies the range and chooses an explicit phrase, the current entry of `Response::$statusTexts` or `unknown status`. It retains the selected string before Zend releases the old one. Empty and binary phrases survive unchanged.

Only ordinary initialized slots can be updated directly. The per-request cache remembers one inherited class with the original properties and native `isInvalid()`. It holds no receiver or phrase. The scoped methods handle hooks, lazy objects, references on writes and custom validation. Invalid codes become observable before validation throws, leaving the old phrase intact. The PHP trait supplies both public methods without the extension and during preload. Native methods have no PHP source location and report `isInternal()`. Their declaring class, parameter names, default values, types and return types match the PHP reference.

The [nine boundary tests](tests/ResponseAssignmentTest.php) make 3,096 assertions per backend, including all 500 valid codes. Replacing the returned phrase with a fixed string in a separate build failed five tests. The [JIT probe](integration/response-assignment.php) checks 4,096 alternating writes before and after preload on each backend. A separate local comparison matched 10,668 weak and 10,548 strict calls in each of three CLI configurations with OPcache off, on and tracing JIT enabled. Each FPM configuration compared 64 requests of 256 sequences per backend in a single reused worker. Both configurations matched the pinned PHP output.

The first two measurements below come from [response reads](benchmarks/response-reads.php). The [16 additional cases](benchmarks/response-assignment.php) cover plain and inherited responses. Values are median nanoseconds per operation on macOS arm64 with PHP 8.5.6 and CLI OPcache. Nine rounds of 120,000 calls alternated the order of the pinned PHP source, revision `d0f00097de` with its own extension and this revision. The final column counts rounds faster than pinned PHP.

| Operation | PHP | Previous extension | Extension | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| `responseStatus` | 103.1 | 88.4 | 53.2 | 9/9 |
| `responseCustom` | 95.6 | 87.1 | 52.3 | 9/9 |
| `statusRead` | 37.8 | 38.5 | 34.0 | 9/9 |
| `statusReadJson` | 37.8 | 37.9 | 34.6 | 9/9 |
| `statusReadRedirect` | 37.5 | 38.0 | 35.0 | 9/9 |
| `statusReadStream` | 37.9 | 37.9 | 34.8 | 9/9 |
| `statusReadChild` | 38.0 | 38.7 | 34.9 | 9/9 |
| `statusWrite` | 90.3 | 76.2 | 41.9 | 9/9 |
| `statusWriteJson` | 90.2 | 81.2 | 41.4 | 9/9 |
| `statusWriteRedirect` | 90.3 | 506.1 | 41.1 | 9/9 |
| `statusWriteStream` | 90.9 | 505.8 | 40.9 | 9/9 |
| `statusWriteChild` | 90.4 | 505.0 | 41.3 | 9/9 |
| `statusUnknown` | 101.4 | 521.8 | 63.6 | 9/9 |
| `statusEmpty` | 96.5 | 87.2 | 52.8 | 9/9 |
| `statusBinary` | 101.0 | 92.7 | 58.9 | 9/9 |
| `statusNamed` | 104.8 | 102.1 | 62.2 | 9/9 |
| `statusChanging` | 172.2 | 998.3 | 71.1 | 9/9 |
| `statusWriteAlternating` | 483.4 | 1649.5 | 194.7 | 9/9 |

The full strict run kept all 631 earlier cases and measured lower extension medians in 642 of 647 cases over five rounds of 3,000 operations. It improved 18 of the 18 cases above. The component performance gate remains open.

## Native response status predicates

### Throwing status hooks under tracing JIT

An [intermittent Linux failure](https://github.com/taciclei/symfony/actions/runs/50445088229/job/155650432706) on PHP 8.5.14 reported `ResponseStatusTest::testVirtualStatusKeepsShortCircuitOrderAndExceptions` as the last test started. The same artifact passed on retry. The log identifies the active test without proving the cause.

The [status hook probe](integration/status-hooks.php) reproduced signal 11 locally on PHP 8.5.6 under tracing JIT without preload. The failing path called a first-class private method through the native predicate when a property hook threw. LLDB located the fault in JIT code reached from the callback. A closure reading the property directly in `Response` scope avoids this path. Rust roots the closure through each call and checks the pending exception before reading the result. The public predicates, virtual property access and short-circuit order remain unchanged.

The same probe completed 4,096 iterations with each of the previous and current extensions, with JIT off, tracing or function JIT, each before and after preload. The [fiber case](tests/StatusHookRecoveryTest.php) suspends a second read, starts another predicate and verifies the original exception on resumption. Forty runs of the 1,544-case HTTP group passed on the updated local build. The Linux failure has no native stack trace to compare with the local reproduction.

The PHP getter and native fallback for `getStatusCode()` share the private `readStatusCodeScoped()` method. Keep the predicate closure's direct property access. Calling that method inside the predicate closure also reproduced signal 11 under function JIT on PHP 8.5.6. With the direct read, the probe passed 10 separate processes per backend in each of tracing and function JIT modes. The scoped PHPStan comparison against the pinned source reported no new diagnostics.

### Predicate implementation

[ResponseStatus](../src/Symfony/Component/HttpFoundation/Internal/ResponseStatus.php) supplies ten zero-argument methods to `Response`. In a persistent extension without configured preloading, Zend imports native methods from this trait. Each method calls a [Rust predicate](src/http_foundation/response/direct.rs) specialized for the requested comparison. Subclasses share this path when Zend retains the original property declaration. The bridge checks the declaration and reads the current value on every call, including through references. The request cache contains class and property metadata only.

`isRedirect(?string $location = null)` keeps its PHP signature so named arguments, coercions and strict type errors retain the original behavior. Rust checks the status and reads the first [Location value](src/http_foundation/headers/lookup.rs) for ordinary response headers. Zend applies PHP's loose comparison. An omitted or null target skips the header entirely. Virtual properties, lazy objects, custom header getters and sparse values use the private reader in the declaring class. This preserves the order of reads, exception identity and warnings.

Reflection reports the original declaring class and public signatures. The additional trait is visible to `class_uses()`, and the ten native methods report `isInternal()` with no PHP source location. With PHP 8.5, preloading a class that imports an internal trait can crash in `preload_fix_trait_methods()`. When `opcache.preload` is set or the extension loads through `dl()`, PHP supplies the trait and routes comparisons through the Rust functions. Without the extension the same file supplies the PHP implementations. A guard also permits an explicit include after the trait has loaded.

The [nine boundary tests](tests/ResponseStatusTest.php) cover 891 assertions per backend. A separate build with inverted redirect handling and the wrong OK predicate failed six cases. The [preload job](tools/ci-responses.sh) runs 977 tests with 2,886 assertions per backend, including the original request, matcher and response tests. In local comparisons, the pinned sources, PHP adapters and extension agreed on 16,384 status sequences in CLI with OPcache off and on and in a reused PHP-FPM worker with and without preloading. Five runs with the tracing JIT gave the same digest. All 101 public and protected method signatures across seven classes matched. The scoped PHPStan comparison retained the same six argument diagnostics as `0683c96bd7`.

The [17 comparisons](benchmarks/response-status.php) use the pinned PHP sources, extension revision `0683c96bd7` with its corresponding PHP adapters and this revision. Each column gives median nanoseconds for 11 alternating rounds of 54,000 calls with CLI OPcache on PHP 8.5.6, macOS arm64. The last column counts rounds faster than the pinned PHP implementation.

| Operation | PHP | Previous extension | Extension | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| `statusEarlyHints` | 45.6 | 51.3 | 35.4 | 11/11 |
| `statusJsonMissing` | 40.3 | 49.2 | 35.2 | 11/11 |
| `statusRedirectClass` | 45.6 | 252.4 | 35.3 | 11/11 |
| `statusRedirectTarget` | 186.1 | 420.7 | 68.4 | 11/11 |
| `statusRedirectOther` | 194.5 | 426.6 | 73.9 | 11/11 |
| `statusStreamSuccess` | 45.5 | 250.2 | 35.4 | 11/11 |
| `statusStreamJsonOk` | 40.3 | 183.5 | 35.4 | 11/11 |
| `statusBinaryOk` | 40.0 | 183.8 | 35.2 | 11/11 |
| `statusCustomServer` | 45.7 | 252.0 | 35.2 | 11/11 |
| `statusCustomClient` | 45.6 | 250.5 | 35.4 | 11/11 |
| `statusCustomForbidden` | 40.1 | 186.9 | 35.3 | 11/11 |
| `statusCustomEmpty` | 42.9 | 185.0 | 35.2 | 11/11 |
| `statusCustomInvalid` | 45.4 | 248.4 | 35.4 | 11/11 |
| `statusGetter` | 45.3 | 252.0 | 35.2 | 11/11 |
| `statusReference` | 50.5 | 265.8 | 48.9 | 11/11 |
| `statusReassigned` | 82.8 | 368.1 | 73.1 | 11/11 |
| `statusAlternating` | 107.9 | 775.2 | 86.4 | 11/11 |

The strict run retained all 511 earlier cases and added these 17. Over seven rounds of 10,000 calls the extension had lower medians in 501 of 528 cases, including all 17 new cases. The 17 cases also ran faster than pinned PHP in all 187 paired rounds of the focused run and had lower medians than the previous extension. The performance gate remains open. Run `python3 rust/tools/benchmark-http-foundation.py --all` for the full check or select `--response-status` for the new group.

The 27 remaining cases without a measured gain were `stack empty`, `virtual expression`, `target create`, `inputInitial`, `sessionAbsent`, `sessionPresent`, `sessionLazy`, `sessionGet`, `factoryRequest`, `missingRequestSession`, `policyHasMaxAge`, `policyNoDirective`, `policyRevalidate`, `localePreserved`, `routeFormatCached`, `parameterValue`, `parameterDefault`, `parameterNull`, `parameterReference`, `serverValue`, `serverPresent`, `inputMap`, `stackMain0`, `stackMain32`, `popEmpty`, `stackCreateEmpty`, `limit reset 4`.

## Response reads and rendering

[Response status and rendering](src/http_foundation/response/direct.rs) read the live status, reason, protocol, content and headers. Status changes use the current PHP status table. Unknown, invalid, referenced and non-string entries retain the scoped setter and the original error order. The range checks share one Rust implementation. For a hooked property, the second comparison can read a different value. A redirect with an overridden header getter keeps the original virtual call and PHP loose comparison.

[Initial response headers](src/http_foundation/headers/initial/response.rs) build the value and spelling maps together. The first validator or expiry field reserves the position of `Cache-Control`. Sorted token directives retain both the original and the computed map so a later mutation can distinguish implicit privacy. The PHP clock supplies a missing date after publication. Quoting, objects, `NAN`, sparse rows, references, duplicate cache fields and an already populated bag take the ordered path.

Integer, float and boolean fields are stored as the string of the typed `set()` parameter. A list keeps its items and their types, as in the `X-Status` list of an HTTP cache entry. `HeaderBag` uses the same rules. Previously, one such value made Rust drop its map and repeat every write through PHP. Values below are microseconds per call, the best of 13 batches on PHP 8.5.6 NTS, macOS arm64, with OPcache and without JIT.

| Construction | PHP | Previous extension | Current extension |
| --- | ---: | ---: | ---: |
| `Response`, 2 fields, one integer | 1.84 | 2.29 | 1.20 |
| `Response`, 2 fields, one boolean | 1.79 | 2.25 | 1.17 |
| `Response`, 10 fields, three integers | 4.52 | 5.30 | 2.18 |
| `JsonResponse`, 3 integers | 2.89 | 3.01 | 1.76 |
| `Response` from an HTTP cache entry | 4.67 | 7.54 | 1.77 |
| `HeaderBag`, 3 fields, two integers | 0.43 | 0.88 | 0.20 |

A `Stringable` value or a `Set-Cookie` field still replays through PHP and stays slower than PHP alone: 2.37 against 1.87 and 3.24 against 2.91. [ScalarHeadersTest.php](tests/ScalarHeadersTest.php) covers the stored types. Rust looks for the values that it refuses before it copies any field. In 180,000 random constructions over three seeds, properties, errors, warnings and conversions matched PHP without the extension.

[Session cookie rendering](src/http_foundation/cookie/session.rs) shares the name escaping rules and the RFC 3986 byte encoder. The [header formatter](src/http_foundation/headers/render.rs) places the repeated `Set-Cookie` lines at their sorted position, preserving domain, path and insertion order. Expiry, deletion, callbacks and custom cookies use the original clock and scoped conversions. Zend keeps ownership of PHP values. The bridge caches property offsets for one request and lends the current fields only for the duration of a callback-free operation.

Preparation can reuse the current content type for an ordinary nonempty response. It still resolves the request method before updating the protocol and checks HTTPS afterwards. HEAD, transfer encoding, attachment rules, missing charsets on text, HTTP/1.0, unset properties and outstanding cookies keep the ordered path. JSON updates retain custom media types and replace `text/javascript` when a callback is removed.

[43 additional tests](tests/ResponseReadTest.php) cover 375 assertions per backend. Shifting the success range by one failed the 200 and 300 cases. Removing the charset guard failed the unset-property case. The unchanged and additional suites run against both backends. Pinned PHP, PHP adapters and the extension agreed on 8,192 response sequences with OPcache off and on, 16,384 mixed response and JSON sequences with a fixed clock, and 15 MVC responses or errors. A separate FPM worker alternated 64 layouts. Startup and dynamic extension loading both passed 100,000 construction and release cycles after warmup.

The [32 comparisons](benchmarks/response-reads.php) use the upstream PHP reference, revision `d8cbc1cae5` and the candidate extension. Each cell reports the median in nanoseconds from eleven rounds of 15,000 operations on macOS ARM64 with PHP 8.5.6 and CLI OPcache. The last column counts rounds with a lower extension time than upstream PHP.

| Operation | PHP | Previous extension | Extension | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| `responseStatus` | 101.4 | 703.3 | 86.9 | 11/11 |
| `responseCustom` | 94.5 | 686.1 | 85.1 | 11/11 |
| `responseOk` | 37.9 | 158.0 | 46.3 | 0/11 |
| `responseSuccess` | 42.8 | 220.5 | 48.5 | 0/11 |
| `responseRedirectClass` | 42.9 | 221.4 | 49.0 | 0/11 |
| `responseLocation` | 175.1 | 386.5 | 102.9 | 11/11 |
| `responseClient` | 43.0 | 221.7 | 49.0 | 0/11 |
| `responseServer` | 42.7 | 221.4 | 48.8 | 0/11 |
| `responseEmpty` | 40.4 | 159.5 | 47.9 | 0/11 |
| `responseInvalid` | 42.8 | 219.7 | 46.4 | 0/11 |
| `responseHeadersNew` | 1117.6 | 5339.2 | 803.5 | 11/11 |
| `responseHeadersDate` | 880.7 | 5264.5 | 431.4 | 11/11 |
| `responseHeadersFields` | 1288.6 | 5939.9 | 579.6 | 11/11 |
| `responseHeadersEtag` | 1219.3 | 7385.2 | 604.0 | 11/11 |
| `responseHeadersExplicit` | 2119.9 | 8531.8 | 988.9 | 11/11 |
| `responseHeadersCase` | 338.0 | 1229.9 | 231.1 | 11/11 |
| `responseHeadersSend` | 363.6 | 1605.3 | 237.9 | 11/11 |
| `responseHeadersRender` | 1013.6 | 402.3 | 405.4 | 11/11 |
| `responseCookie` | 453.7 | 1103.0 | 128.3 | 11/11 |
| `responseCookieHeaders` | 1773.0 | 7588.3 | 677.4 | 11/11 |
| `responseCookieRender` | 1910.4 | 8289.8 | 499.2 | 11/11 |
| `responseRender` | 1151.3 | 1026.3 | 238.8 | 11/11 |
| `responseRenderJson` | 1151.3 | 1027.4 | 237.9 | 11/11 |
| `responseMaxAge` | 137.8 | 1230.3 | 85.5 | 11/11 |
| `responseSharedAge` | 110.9 | 912.6 | 78.6 | 11/11 |
| `responseNoAge` | 253.1 | 1298.6 | 72.8 | 11/11 |
| `responseNewStatus` | 314.6 | 1202.9 | 220.4 | 11/11 |
| `responseNewFields` | 1607.1 | 7266.3 | 777.8 | 11/11 |
| `responseNewRender` | 2690.1 | 8279.3 | 919.2 | 11/11 |
| `responseNewJson` | 3272.2 | 10575.6 | 2236.8 | 11/11 |
| `responsePrepare` | 4048.1 | 11865.2 | 1175.0 | 11/11 |
| `responsePrepareJson` | 4641.7 | 14326.4 | 2523.8 | 11/11 |

The focused run recorded lower medians than pinned PHP in 25 of 32 cases and lower medians than the previous build in 31 of 32 cases. The focused run did not show a gain for `responseOk`, `responseSuccess`, `responseRedirectClass`, `responseClient`, `responseServer`, `responseEmpty`, `responseInvalid`. The strict run used seven rounds of 10,000 operations and measured lower medians than PHP in 402 of 437 cases, including 25 of 32 new cases. The new cases without a gain were `responseOk`, `responseSuccess`, `responseRedirectClass`, `responseClient`, `responseServer`, `responseEmpty`, `responseInvalid`. The component performance gate remains open.

The FPM comparison constructs an HTTPS request and a JSON response, prepares it, checks the status and shared cache lifetime, reads the original header names and renders the response. The expected bytes and values are checked on every iteration. Across six alternating worker pairs with one warmup and nine timed requests of 10,000 iterations per worker, the median was 5,057.1 ns with the extension and 7,687.6 ns with pinned PHP. The extension had a lower median in 6 of six worker pairs. These times exclude transport, routing and controller execution.

## Response construction, status and preparation boundary

| Surface | Rust responsibility | Retained PHP or Zend boundary |
| --- | --- | --- |
| Constructor | Content, status and protocol setter order, stopping after exceptions or destructor failure | HeaderBag selection/construction, original writingHeaders flag and hooked header assignment |
| Status update | Write-before-validation, virtual isInvalid, success/error selection | Typed property assignment, self-scoped status text map, Stringable conversion and original exception formatting |
| Status predicates and redirect | Range checks, short-circuit decisions, repeated reads and status membership | Scoped property reads and PHP loose Location comparison |
| Text rendering | CRLF framing, binary assembly and false-content handling | Scoped sprintf property evaluation, header string conversion and virtual getContent |
| prepare | Empty/informational policy, MIME/charset choice, HEAD length policy, transfer encoding, protocol/cache decisions and cookie traversal | Snapshot ownership, property reads, PHP protocol comparison, virtual/protected hooks, ini_set and scoped cookie calls |
| IE download compatibility | Case-insensitive disposition search, secure-request selection and version threshold | Original Zend PCRE patterns, limits, diagnostics and integer conversion |
| Safe content | Preference header selection/removal and Vary call order | Live header property reads and virtual setVary |

Preparation retains the original header object even when a setter or protected hook replaces the response property.
HEAD captures Content-Length before clearing the body, then restores only a truthy value; the string `0` remains falsey.
MIME detection repeats the original header reads and captures charset before later callbacks. Binary strings remain bytes, including non-UTF-8 and NUL values.
Protocol and redirect comparisons retain PHP loose equality, while header values requiring strict equality remain strict.
Informational responses short-circuit the empty predicate and clear the request-local default_mimetype setting.
The IE match remains case-insensitive but its original version replacement remains case-sensitive. This difference is observable for lowercase user agents.
Cookies keep foreach order, magic method calls, argument counts and partial effects before an invalid cookie fails.
The current cookie is assigned through the existing Zend reference bridge. A PHP callback argument had retained the next cookie when destruction of the previous cookie failed; a new weak-reference case reproduces the defect and passes with direct assignment.
Scoped finally cleanup releases the header snapshot before an exception reaches the caller, even when exception traces retain callback arguments.
A temporary object returned by an overridden setter is destroyed before subsequent mutations; a destructor exception stops that sequence.
No persistent PHP object ownership is hidden in Rust, and no new unsafe Rust operation or public/protected Symfony API is added.

The slice adds 39 cases and 107 assertions in two new files. The combined supplemental suite now has 615 cases and 1,623 assertions per backend.
The preceding Response routing fails 18 native-path assertions. Independent mutations to validation order, repeated reads, HEAD length truthiness, framing, Vary arguments, header cleanup and IE case rules are rejected.
An altered expiration value is also rejected by the FPM gate. Mutations touch only the implementation and are restored before full validation.
Eight extra FPM requests bring each backend/worker/autoload mode to 117 requests, including recovery after invalid status writes and default_mimetype isolation across requests.
Normal and authoritative Composer modes run the same scenarios.

The following slices cover Response cache/conditional and transport policy. Specialized responses still require replacement.
Direct content/version/charset getters and setters, cloning, the status map and public/protected metadata remain PHP engine operations.
Cookie and HeaderUtils follow below; the other previously listed HttpFoundation dependencies remain PHP pending their own slices.

## Response cache and conditional boundary

| Surface | Rust responsibility | Retained PHP or Zend boundary |
| --- | --- | --- |
| Cache predicates | Allowed status membership, directive truthiness, virtual validator/freshness calls and short-circuit rules | Scoped property reads and original HeaderBag methods |
| Privacy, immutability, shared maximum age and expire | Mutation ordering, freshness selection and header receiver ownership | Live property reads and virtual methods |
| setCache | Whole-key validation before mutation, ordered setters, directive traversal, underscore replacement and final privacy precedence | Private constant data map, PHP scalar argument coercion and original exception formatting |
| Age and maximum age | Explicit-age precedence, s-maxage/max-age/expiration selection and nonnegative clamping | Integer casts, namespace-aware clock, platform timestamp expressions, date objects and scoped cleanup |
| TTL getters/setters | Null short-circuit, checked addition/subtraction and PHP-compatible overflow to float | Virtual methods and PHP typed return/argument checks |
| Nullable date setters | Null/removal selection | Original DateTime conversion, UTC formatting, parameter replacement and property access |
| ETag and conditional responses | Binary framing, weak prefix handling, strict matching, wildcard selection, validator/date precedence and 304 mutation sequence | Zend conversion diagnostics for non-string tags, date comparison and the original RuntimeException-only catch |
| Vary | Array traversal and current-item assignment | Zend PCRE splitting, array_merge diagnostics and explicit local cleanup |

All unsupported cache keys are reported in input order before calling any setter. Null options remain absent for isset purposes.
Setters may change referenced option values; subsequent reads observe those changes. Boolean directives follow the original constant order, then public and private options run in that order.
Expiration retains the receiver selected before getMaxAge, then rereads the property for Expires removal.
Integer overflow is not saturated or wrapped: it follows PHP's float promotion and existing return or parameter type checks.
Clock and timestamp expressions remain scoped PHP operations, preserving namespace clock interception, platform differences and virtual DateTime methods.
Date temporaries are cleared before errors reach the caller even when exception traces retain callback arguments.
A weak Stringable ETag is converted once for the prefix check and again for substring extraction. A Stringable with no weak prefix remains an object for strict comparison.
Nonempty request tags with a response ETag suppress the date branch, even when no tag matches. A null response ETag retains the original date fallback.
The current tag and Vary item are held in Zend-visible PHP references and assigned through the existing native reference bridge.
Vary keeps duplicate names, empty pieces and binary bytes; a failed PCRE split reaches the same array_merge TypeError.

The slice adds 65 cases and 185 assertions in three new files. The combined supplemental suite has 680 cases and 1,808 assertions per backend.
Eight additional FPM requests bring each backend/worker/autoload mode to 125 requests, exercising freshness, TTL setters, validator precedence, 304 cleanup and explicit expiration.
No existing test, fixture or expectation module is changed.
The preceding Response routing fails 31 native-path cases. Independent mutations to whole-option validation, TTL overflow, expiration receiver order, extra tag conversion, validator precedence, Vary empty pieces and date cleanup are rejected. The FPM gate rejects an incorrect status after matching a validator.

This earlier implementation delegated date and validator access, immutable and Vary checks and individual directive changes to PHP. See [response cache policies](#response-cache-policies-and-conditional-requests) for the current paths.
setDate retains its DateTime operations; getExpires retains its RuntimeException catch and date-construction fallback. `cacheControl()` constructs the PHP wrapper for [targeted cache control](#targeted-cache-control).
The following slice covers Response transport and output buffers. Specialized responses precede the later HttpFoundation dependencies.

## Response transport boundary

| Surface | Rust responsibility | Retained PHP or Zend boundary |
| --- | --- | --- |
| sendHeaders | Already-sent and informational selection, strict previous-value checks, ordered header/cookie traversal, Content-Type replacement and previous-value reset | Namespaced SAPI calls, PHP string conversion before live status reads, array_diff, typed private sentHeaders writes and scoped status-line formatting |
| send | Virtual header/content call order, flush selection, finish-function precedence and console exclusion | Original virtual argument counts, PHP finish/flush calls and late-static closeOutputBuffers |
| closeOutputBuffers | Snapshot traversal, post-decrement indexing, legacy del precedence, removable/flushable/cleanable flags and stopping policy | Namespaced output functions, engine diagnostics for unusual rows and PHP callback exceptions |
| sendContent | No policy to replace | Original direct echo of the hooked content property |

Native array traversal keeps binary values and numeric keys. Non-array header groups use a scoped PHP generator to retain foreach visibility and warnings without adding the iterable to exception-trace arguments.
The current header name, values and cookie live in Zend-visible references. Scoped finally cleanup releases them before an exception reaches the caller, including when zend.exception_ignore_args is disabled.
The final status override does not alter the response's stored status or reason phrase. String conversion can change the stored status before an individual header is sent.
Temporary values returned by virtual send methods are destroyed before the next operation; destructor failures stop sending.
No SAPI operation or application callback is reimplemented outside the PHP engine. No new unsafe Rust operation or public/protected Symfony API is added.

The slice adds 8 PHPUnit cases and 21 assertions; the complete supplemental suite has 688 cases and 1,829 assertions per backend.
Eighteen isolated CLI scenarios per backend exercise supported/unsupported informational headers, changed and additive values, conversion, iterable/scalar groups, exception cleanup, finish precedence, sparse buffer snapshots and legacy flags.
Eleven real FPM exchanges extend each normal worker to 136 requests per backend and autoload mode. They check actual repeated headers, cookies, HEAD/204/304 bodies, status overrides, invalid newlines, already-sent warnings and continued PHP execution after fastcgi_finish_request.
A second private single-worker pool starts with fastcgi_finish_request disabled and executes four requests for fallback buffer closure, a nonremovable buffer, flush=false and recovery. Disabling this function after OPcache has compiled Response would compare against a stale constant-folded function_exists result, so the configuration is fixed before compilation.
The FastCGI reader preserves raw headers/body for these probes while retaining the original JSON checks for all earlier lifecycle scenarios.
Supported informational behavior is tested through CLI SAPI shims; real FPM covers the unsupported branch. This does not certify real FrankenPHP early hints, whose original optional case remains unchanged.

Restoring the preceding PHP routing fails three PHPUnit native-path cases and the CLI header marker. Independent implementation mutations to informational state, additive values, temporary cleanup, finish precedence, buffer flags and dispatch are rejected. The wire gate detects lost repeated headers and bypassed late-static buffer dispatch.
All implementation mutations are restored before the complete component, integration, lifecycle and Rust quality gates. No existing test, fixture or expectation module changes.
JsonResponse and RedirectResponse follow below. Streamed/binary responses, Cookie, HeaderUtils, Session storage and the other previously listed dependencies remain separate slices. No performance gain is claimed.

### Header and event callback measurements

Rust calls the PHP closures directly with stack arguments. Named functions, array callables and invokable objects still use the general PHP call path. Each lookup reads the current callback so a replacement during delivery takes effect on the next event.

The native header callbacks share a private PHP method. This keeps namespace lookup in one scope when OPcache shares the resolution of `header()` across call sites. The event wrapper resolves `is_iterable()` before calling the producer. Both orders matter when a value conversion or a producer declares a namespaced function.

The table compares the [pinned PHP component](baseline.json) and two extension builds. It shows median nanoseconds per call on macOS ARM64 with PHP 8.5.6 NTS and CLI OPcache. Each of 15 rounds used 100 warmup calls and 6,000 measured calls per case. The run rotated the order of the three builds and their two branch PHP controls.

| Operation | Pinned PHP | Rust at `10fb107b66` | Updated Rust | Time saved vs previous Rust |
| --- | ---: | ---: | ---: | ---: |
| Default headers | 765.7 | 2,806.6 | 2,602.7 | 7.3% |
| Multiple header values | 1,529.9 | 4,907.6 | 4,526.2 | 7.8% |
| Two cookies | 3,277.5 | 7,996.9 | 7,867.8 | 1.6% |
| Empty event list | 54.2 | 534.3 | 491.9 | 7.9% |
| Three events | 224.2 | 1,250.5 | 1,036.1 | 17.1% |

All five calls still take longer than the pinned PHP implementation. The [regular report](PERFORMANCE.md#foundation-calls) records a separate comparison with the same branch running without the extension. The header cases reuse a response in CLI. The event cases invoke the registered callback and count sends without encoding or network I/O. The CLI and PHP-FPM checks above cover actual output and error handling.

## JSON and redirect response boundary

| Surface | Rust responsibility | Retained PHP or Zend boundary |
| --- | --- | --- |
| JsonResponse construction | Raw-input validation, null default selection and virtual setter choice after parent initialization | Numeric/Stringable semantics, ArrayObject construction, original TypeError formatting and scoped calls |
| setCallback | Byte splitting, ordered PCRE checks, strict reserved-name membership and write/update sequencing | Original Unicode PCRE pattern and limits, typed callback assignment and protected update call |
| setData | Post-serialization flag selection, last-error validation and exact Exception class/message-prefix unwrapping | JSON encoder, local assignment/catch scope, error messages and typed virtual setJson call |
| JSON update | Null callback selection, exact Content-Type replacement, short-circuit reads and live header receivers | PHP sprintf evaluation, hooked data access and typed setContent conversion/destruction |
| Redirect construction | Virtual target setter before validation, original-status permanent-cache selection and header removal | Parent constructor, original exception formatting and namespace key-case/array-key operations |
| Redirect target | Empty-string rejection, write/content/header sequencing and byte-preserving HTML framing | Hooked target assignment, htmlspecialchars with original flags/UTF-8, typed virtual methods and live header access |

JSON encoding options are read again after user serialization; a callback that changes them affects post-encoding error handling.
Partial-output and throw flags retain the engine's precedence. Only an exact Exception with a Failed calling prefix unwraps its previous throwable; subclasses, other messages and Errors keep their identity.
JSONP validation retains Unicode matching, PCRE limits and its original dot splitting, including rejection of a dot inside a quoted bracket selector.
Callback validation completes before assignment. A later update failure retains the earlier callback or data write.
Custom media types remain untouched unless the value is exactly text/javascript. Header changes can alter callback/data before final rendering.
PHP retains the original typed setContent expression because a fresh Stringable returned by a property hook is destroyed during argument conversion before the virtual method runs.
An initial native argument path delayed this destruction; both normal and throwing-destructor cases reproduce the discrepancy and pass after retaining the scoped engine operation. The throwing case preserves PHP's content mutation before the exception reaches the caller.
Redirects validate status after publishing the target, body and headers. A permanent-cache decision uses the original constructor argument even when an override changes the response status.
Explicit cache-control keys count as present with null values and mixed casing. Content and Location overrides can replace the header object before the next header is written.
Invalid UTF-8 produces the original empty escaped text while Location retains the raw URL; NUL bytes remain bytes. A temporary virtual content result is destroyed before header publication.

The slice adds 53 cases and 142 assertions in two new files. The combined supplemental suite has 741 cases and 1,971 assertions per backend.
Ten additional FPM wire exchanges bring each normal worker to 146 requests per backend and autoload mode; the separate four-request fallback pool remains unchanged.
They exercise JSON/JSONP, raw JSON, invalid UTF-8, rejected callbacks, permanent redirects, invalid/empty redirect construction and subsequent recovery in the same worker.
Restoring the preceding PHP routing fails 19 native-path cases. Independent mutations to raw validation, live encoding options, reserved names, exception class/prefix, exact media types, JSONP null handling, redirect status and HTML framing are rejected. FPM rejects removal of an explicit permanent-cache header.
No existing tests, fixtures or expectation modules change. The complete original component and integration suites remain the gate.

JsonResponse::fromJsonString retains late-static construction. setJson, getEncodingOptions and setEncodingOptions retain direct property/delegation operations and the PHP JSON decoder. RedirectResponse::getTargetUrl remains a direct typed getter.
StreamedResponse and StreamedJsonResponse follow below. EventStreamResponse, BinaryFileResponse and their helpers still require replacement, followed by the remaining HttpFoundation dependencies. No full-component, MVC/DI or performance claim is made.

## Streamed JSON rows

[The Rust iterator](src/http_foundation/response/streamed/json.rs) emits the delimiter and map key before inspecting the current value. A buffer handler or key conversion may run PHP code at either step. Rust passes ordinary rows straight to the PHP encoder. The iterator advances only after the row is written. This keeps the generator lazy, preserves separate output chunks and leaves an already emitted prefix visible on failure.

For arrays, the scan accepts finite scalar leaves and UTF-8 text. A suffix matching Symfony’s placeholder may still split the serialized bytes after an escaped quote. Removing invalid UTF-8 can also create a marker. Both cases retain the split operation. For object leaves, the extension copies the paths containing replacements and keeps the objects in traversal order. Serializers run when their position is reached. Reference assignments, literal markers, namespace overrides and arrays beyond 16 levels use the scoped PHP walk. Rust drops an incomplete projection before that walk begins. The PHP adapter checks for the optional helper so older binaries keep their original callbacks.

[Eight regression tests](tests/StreamedJsonRowTest.php) cover timing, map keys, flags, shared subarrays, sparse and binary keys, mixed rows, references, placeholder collisions and failed writes. A separate local comparison of 5,000 seeded cases checked output chunks, warnings and exceptions against the pinned PHP sources. Each runtime matched its own reference on PHP 8.5.6 and 8.5.14 debug. Forty cases differed between those runtimes even with the reference sources. The older extension and a run with the preparation helper disabled matched PHP 8.5.6 as well.

[The public report](PERFORMANCE.md#foundation-calls) includes all eight 1,000-item workloads. The original two-field rows took [2.54 ms in the previous build](https://github.com/taciclei/symfony/blob/37e7590f2dde2f48abf32b9cf21109bd4bd3b08d/rust/PERFORMANCE.md#foundation-calls). Results depend on the shape of each row.

### Native rows

The adapter's `emit`, `row` and `key` closures only echo a string or an encoded value. The [bridge](src/zend_bridge.c) recognizes them by the declaring method in their name and reads their captured flags. The [writer](src/http_foundation/response/streamed/json.rs) then calls PHP's JSON encoder and output layer directly. Other callbacks still run in PHP.

Scalars, text, arrays and `stdClass` objects qualify if their contents do too. Serializers, enums, hooks, lazy objects, other classes and references keep the closures. So do namespaced overrides, observers and `JSON_PARTIAL_OUTPUT_ON_ERROR`. If a value cannot be encoded, nothing has been written and PHP encodes it again to throw. `json_last_error()` keeps its value.

A row with `stdClass` leaves becomes one write instead of several. Rust does this only if the active output buffer has no chunk size, or if headers have been sent and nothing is buffered. `JSON_PRETTY_PRINT` keeps the separate writes because the indentation depends on them.

Median µs per 1,000 items over five rounds on PHP 8.5.6, macOS arm64, CLI OPcache enabled:

| Contents | Pinned PHP | Previous extension | Extension |
| --- | ---: | ---: | ---: |
| Two-field rows | 489.7 | 263.1 | 186.6 |
| Numbers | 108.7 | 159.1 | 89.7 |
| Strings | 115.5 | 170.3 | 96.5 |
| Empty arrays | 266.3 | 172.6 | 100.2 |
| Nested rows | 1,011.4 | 452.3 | 385.1 |
| Keyed rows | 560.2 | 379.4 | 331.6 |
| Long text | 1,053.5 | 915.5 | 839.0 |
| Rows with objects | 702.9 | 1,408.7 | 260.5 |

The previous column comes from the earlier 11-round report. A random comparison of 64,000 responses matched pinned PHP with the JIT off and with tracing JIT. It covered output chunks, warnings, exceptions, destructors, twelve flag sets and handlers that change referenced values.

### Streaming object leaves

When a row contains objects, the encoder first returns a string with quoted placeholders. Rust keeps this string alive and scans it in order. It creates a PHP string only for the fragment about to be emitted. This avoids a PHP array of all fragments for sequential keys. The searcher for the standard placeholder holds only literal bytes. A different placeholder gets its own searcher. The last fragment still comes from the end of the encoded string, even if an escaped quote introduced an extra match. Sparse callback keys and missing offsets use Zend array access to preserve warnings.

During a single iterable, Rust remembers whether the last row used PHP's built-in functions. Array rows need `array_walk_recursive`, other direct values need `is_iterable`, and both need `json_encode`. A change in row kind, function count or used table slots triggers a fresh lookup. The lookup cache stores only the row kind and the two counts. User callbacks still run between fragments and can change the following object.

The [Rust tests](src/http_foundation/response/streamed/json.rs) cover lookup reuse, changes in the function table, request resets, marker boundaries and binary strings. On PHP 8.5.6, all 5,000 seeded responses matched the pinned implementation with the JIT off and again with tracing JIT. The comparison included output chunks, exceptions and warnings. The CLI and PHP-FPM checks also ran with both Composer autoload modes.

### Iteration and callback lifetime

The [stream iterator](src/http_foundation/response/streamed/walk.rs) transfers an ordinary fetched value or key directly to the destination slot. A PHP reference stays alive through `key()`, which can change the value returned by `current()`. Rust reads through the reference after the key callback and keeps its container alive until assignment finishes. It checks for exceptions after releasing the temporary. Streamed chunks and server-sent events share this iterator.

The iterator now checks Zend's exception flag on the executing PHP thread after each operation. It retains a current value only after checking for an exception and a missing pointer. No pointer to the iterator's borrowed value survives the next call into PHP.

For JSON, the [writer](src/http_foundation/response/streamed/json.rs) resolves the [ordinary PHP closures](src/http_foundation/response/streamed/callback.rs) for `emit` and `row` once per traversal. The callback table passed by value keeps each closure and its receiver alive. PHP still executes every call with its original scope. References, callable wrappers, generators and deprecated functions keep dynamic dispatch. The writer releases its borrows before the operation returns.

When PHP reenters Rust to prepare a row and then write its object leaves, two request-local entries remember successful built-in checks separately for arrays and values. They store only the row kind and function table counts. A changed count forces another lookup. Both entries are cleared at the beginning and end of each request.

### Iterator and callback measurements

The [component benchmark](benchmarks/component-calls.php) ran in three fresh processes per round with the order rotated over 18 rounds on PHP 8.5.6, macOS arm64, CLI OPcache enabled. Each process timed 20 responses per shape, each with 1,000 items. Times are median microseconds per response, including the output buffer. The last two columns compare the extension builds.

| Contents | PHP `42c5c3beed` | Previous `3cb8da56f6` | New `0920645481` | Time saved | Faster rounds |
| --- | ---: | ---: | ---: | ---: | ---: |
| Two-field rows | 484.28 | 294.57 | 260.70 | 11.50% | 18/18 |
| Numbers | 107.40 | 199.95 | 161.22 | 19.37% | 18/18 |
| Strings | 112.38 | 207.28 | 167.17 | 19.35% | 18/18 |
| Empty arrays | 266.14 | 213.76 | 174.74 | 18.25% | 18/18 |
| Nested rows | 989.69 | 489.41 | 451.87 | 7.67% | 18/18 |
| Keyed rows | 555.37 | 412.20 | 380.99 | 7.57% | 18/18 |
| Long text | 1,058.67 | 937.94 | 897.62 | 4.30% | 18/18 |
| Rows with objects | 686.73 | 1,514.39 | 1,388.71 | 8.30% | 18/18 |

Every shape improved against the previous build. Five also beat pinned PHP. Numbers, strings and rows containing objects remain slower. The [11-round report](PERFORMANCE.md#foundation-calls) includes the PHP adapter and raw samples for all 21 calls.

The 104 existing streaming tests passed with 221 assertions with OPcache disabled, enabled and tracing JIT enabled on PHP 8.5.6. A separate Rust build that read the value before `key()` changed its reference failed [the iterator order test](tests/StreamedJsonResponseBoundaryTest.php). The corrected extension also passed on debug PHP 8.5.14. On each runtime 5,000 seeded responses matched the pinned PHP implementation, including fragments, warnings and exceptions. With PHP-FPM on 8.5.6, a single worker per backend alternated eight batches of 5,000 responses with eight requests defining namespace overrides. All 16 requests matched the reference in each mode.

### Streamed JSON measurements

On PHP 8.5.6 (Darwin arm64, NTS), a separate 16-round run compared [pinned PHP](https://github.com/taciclei/symfony/commit/42c5c3beede03d0783a2d9d49161a53ca8957fcd) with three builds of the extension. The builds cover the [initial version](https://github.com/taciclei/symfony/commit/8b307a73017d29631937bdd6308b7487bba9f698), [fragment scanning](https://github.com/taciclei/symfony/commit/206f6cb5df3cbbbe60bd808207317fec1b3c79a7) and [fragment scanning with the new iterator and writer](https://github.com/taciclei/symfony/commit/faa43e31b64d7c66dd28978db7b5e70d150a8f36). Each build occupied every position in the run order four times. The table gives median microseconds per response, with 20 responses per round for each [workload](benchmarks/component-calls.php). The last two columns compare the final and initial extension builds.

| 1,000 items | PHP (µs) | Initial (µs) | Fragments (µs) | Final (µs) | Time saved | Rounds faster |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Two-field rows | 484.25 | 378.36 | 326.38 | 293.31 | 22.48% | 16/16 |
| Numbers | 107.48 | 277.84 | 229.41 | 200.78 | 27.73% | 16/16 |
| Strings | 112.24 | 284.96 | 235.56 | 207.54 | 27.17% | 16/16 |
| Empty arrays | 265.88 | 297.22 | 242.32 | 212.07 | 28.65% | 16/16 |
| Nested rows | 991.43 | 575.16 | 522.08 | 488.95 | 14.99% | 16/16 |
| Keyed rows | 553.33 | 497.92 | 444.45 | 410.77 | 17.50% | 16/16 |
| Long text | 1,057.66 | 1,018.59 | 966.33 | 932.10 | 8.49% | 16/16 |
| Rows with objects | 683.85 | 1,926.95 | 1,568.25 | 1,516.67 | 21.29% | 16/16 |

The [later comparison](#iterator-and-callback-measurements) measures the additional effect of resolving callbacks once and checking the iterator directly.

## Streamed response boundary

| Surface | Rust responsibility | Retained PHP or Zend boundary |
| --- | --- | --- |
| StreamedResponse construction | Callable-before-iterable selection, falsey input handling and reset sequence | Parent constructor, virtual setters and scoped state writes |
| sendHeaders | One-shot guard and null/noninformational status selection before parent emission | Private flag access and scoped parent call with the original argument |
| sendContent and setContent | State checks, mark-before-invoke behavior and nonnull content rejection | Hooked properties, isset, original exceptions and scoped callback invocation |
| setChunks callback | Incremental iteration, current-item assignment and emit/flush ordering | Original closure capture, Zend iterators/references, echo and suppressed ob_flush followed by flush |
| JSON initialization and dispatch | Falsey media-type default, encoding flags, array/iterable/JsonSerializable selection | Live header access, PHP is_iterable, scoped private methods and JSON encoder |
| JSON arrays | Placeholder identification, replacement order, byte splitting and interleaving | array_walk_recursive copy/reference/recursion behavior, typed reference writes, encoder and scoped cleanup |
| JSON iterables | Strict first-key list/map choice, delimiters and incremental iteration | Zend Iterator/IteratorAggregate operations, key conversion, JSON encoding and item cleanup |

A streamed response marks itself before checking for a missing callback or invoking it. A failing callback cannot be retried by sendContent; calling getCallback manually retains the original reusable closure behavior.
Explicit informational headers do not mark the response as complete; a final/null status marks it before the parent can fail.
The chunk iterator never requests keys. JSON iteration retrieves current before key, retains a current reference until key has executed, and then assigns value and key in Zend's foreach order.
Iterator destruction occurs before the closing JSON delimiter, including destructor output and exceptions. No iterator or callback is retained in a persistent native owner.
Only a first key of integer zero selects a list. Later keys cannot change that choice; an empty iterable always produces an empty list regardless of JSON_FORCE_OBJECT.
JSON_NUMERIC_CHECK remains active for values and is masked for keys. JsonSerializable takes precedence over iterable traversal.
Array placeholder expansion preserves original token order, external reference replacement and typed-reference failures before output. It also preserves the original placeholder-shaped container-key behavior, including its malformed output, rather than changing the upstream contract.
PHP finally blocks release the generator list and current item after native failure; exception argument retention must not keep unvisited placeholder objects alive past the original boundary.
StreamedResponse setCallback/getCallback/getContent remain direct property, first-class callable or constant-return operations. JSON codecs and array_walk_recursive remain engine boundaries.

Two new boundary files add 36 cases and 81 assertions. All 29 original streamed response cases and their 38 assertions pass unchanged in each backend; the combined supplemental suite has 777 cases and 2,052 assertions.
Six CLI cases validate supported informational status handling, mark-before-parent failure state, warning suppression, flush ordering and partial output.
Ten FPM exchanges bring the normal worker to 156 requests per backend/autoload mode, followed by the unchanged four-request fallback pool.
The FastCGI reader acknowledges the first emitted body piece; the PHP generator waits for that acknowledgment before it can continue. A mutation suppressing incremental flush fails this handshake.
Other wire cases cover JSON maps/nesting, partial chunk/JSON failure, suppressed generators for HEAD and 204, and same-worker recovery.
Restoring the preceding routing fails eight native-path cases. Separate implementation mutations to callback state, informational guards, current references, unused keys, iterator destruction, first-key selection, numeric-key options, placeholder ordering, warning suppression and cleanup fail their corresponding controls.
All mutations are restored before final quality, component, integration and normal/authoritative lifecycle checks. No existing test, fixture or expectation module changes.
EventStreamResponse follows below; BinaryFileResponse and remaining HttpFoundation dependencies are next. No performance or complete-component claim is made.

## Server-sent event boundary

| Surface | Rust responsibility | Retained PHP or Zend boundary |
| --- | --- | --- |
| EventStreamResponse construction | Default-header union with exact key presence and ordering | Promoted retry property, parent construction and Zend array references/copy-on-write |
| setCallback | First-wrapper versus parent replacement selection | Hooked callback access, closure capture, scoped user call with the response argument and first-class callable conversion |
| Event loop | Iterable selection, traversal, typed send sequencing and abort-before-advance policy | Namespace is_iterable/connection_aborted, Zend iterators, virtual sendEvent argument conversion and cleanup |
| sendEvent | Positive retry selection, last-retry publication, fallback deduplication, part traversal and console-SAPI policy | Private properties, virtual retry methods, echo, late-static buffer closure and namespace flush |
| ServerEvent head | Ordered field selection, PHP truthiness, positive retry formatting and binary-safe framing | Private reads, scoped field/singleLine codecs and PCRE error state |
| ServerEvent data | Iterable versus strictly nonempty scalar policy after resuming the header yield | Actual PHP Generator, suspended foreach, typed field conversion, PCRE splitting/joining and final yield |

The first callback wrapper passes the response to the producer; replacing an existing callback uses the parent callable behavior and does not add that argument.
An aborted connection is checked only after a successful send and stops traversal before next(). Invalid events or send failures cannot reach that check.
Explicit positive event retries update the last value. A changed positive response fallback is assigned before invoking setRetry, so a failing override still changes the next event's fallback decision.
Default headers use a case-sensitive union before HeaderBag normalization. Null exact-case values count as present; differently cased keys retain the upstream precedence.
ServerEvent continues returning a Generator with the original suspension points, integer keys, send/throw behavior and null final return. Data is reread after the head yield; replacing it during an active data foreach does not replace that iteration snapshot.
The data foreach stays in the PHP generator frame because moving it into an eagerly consumed native call would change suspension and lifetime behavior. PHP also retains the original PCRE splitter and namespace string codecs, preserving configured-limit errors and typed conversion.
A namespace is_iterable override can reject a Stringable iterable. Native selection must compare strictly with the empty string rather than requiring a string immediately; the original scoped field call still performs conversion.
No hidden persistent iterator ownership or unsafe operation is added. Direct getters/setters and constructor property promotion remain PHP engine operations.

Seventeen new boundary cases add 58 assertions. Fourteen unchanged original SSE cases pass with 22 assertions in each backend; that slice brought the supplemental suite to 794 cases and 2,110 assertions.
Ten isolated CLI cases cover continuing/aborted arrays and generators, abort/send/current failures, noniterable producers, invalid events, unused keys, namespace hooks and suppressed console flushing.
Eight FPM exchanges bring each normal worker to 164 requests per backend and autoload mode, plus four unchanged fallback-pool requests. The client acknowledges received data before either the event producer or nested data generator can continue.
Wire checks verify exact headers/body, close/flush ordering for every yielded part, retry deduplication, partial failure, suppressed generators on HEAD/204 and recovery in the same worker.
The connection_aborted outcomes use controlled CLI namespace hooks. Actual client disconnection across web servers and other worker SAPIs remains a separate runtime validation requirement.
Restoring the previous routing fails four native-path cases. Independent mutations to cleanup, explicit null headers, callback replacement, retry publication/deduplication, field truthiness, zero data and abort handling fail the new checks; suppressing SSE buffer closure/flush fails the FPM acknowledgment handshake.
All implementation mutations are restored before complete component, integration, normal/authoritative lifecycle and Rust quality gates. Existing tests, fixtures and expectation modules remain unchanged.
BinaryFileResponse follows below; remaining HttpFoundation helpers and Session storage precede the full-component gate. MVC/DI and performance gates remain open.

## BinaryFileResponse boundary

| Surface | Rust responsibility | Retained PHP or Zend boundary |
| --- | --- | --- |
| Construction and setFile | Virtual setter order, temporary/file selection, readability and optional header policy | Parent construction, scoped parameter/property writes, File construction and original exceptions |
| Chunk/content validation and dates | Positive chunk selection, strict null content policy and temporary-time versus file-mtime selection | Hooked properties, namespace time, filesystem metadata, DateTime construction and virtual setters |
| Content-Disposition | Empty-name/fallback selection, encoding fallback and byte-preserving character traversal | Multibyte/PCRE codecs, filename lookup, HeaderUtils via makeDisposition and live header receiver reads |
| Preparation and ranges | Status/method gates, file-size selection, range grammar result handling, clamping and partial state/header sequencing | Parent preparation, MIME/file/stat operations, original PCRE and integer conversion, scoped hooks and PHP overflow/mixed arithmetic |
| If-Range | Strict ETag/null match before date lookup and strict date-text match | Virtual getters, original date formatting and scoped local cleanup |
| Sendfile | Trusted allowlist, path fallback, first matching mapping and range precedence | HeaderUtils splitting, unpack warnings, namespace prefix/URL codecs and live file/header properties |
| Sending | Open/rewind/seek sequence, chunk selection, partial-write loop, false/abort exit and normal close | SPL streams, namespace output functions, ignore_user_abort, hooked state and byte slicing |
| Final deletion | Temporary/null, enabled and existence selection after every send exit | PHP finally, fresh pathname reads, namespace unlink, exception chaining and local release order |

Temporary state is published before conversion/readability can fail; the previous file remains until publication. Optional setters remain virtual and stop at the first failure. A disposition string of "0" is falsey as in PHP.
Filename fallback replaces percent and nonprintable/non-ASCII leading bytes, retaining multibyte detection and its 8bit fallback. Headers are reread after makeDisposition because an override can replace the bag.
A false regular-file size returns before transfer-encoding removal or HEAD suppression. Accept-Ranges captures its header receiver before an overridden request method can replace it.
Integer arithmetic uses checked Rust operations and delegates overflow/mixed values to PHP. A SplTempFileObject fstat override can return a floating size; PHP min/max selection affects both type and formatting near PHP_INT_MAX and must not be replaced with a simple comparison.
Range parsing preserves the original PCRE pattern, final-newline behavior and configured-limit errors. Invalid ranges retain the original 200/416 distinction, and If-Range null tags can match without a date read.
X-Sendfile, X-Accel-Redirect and X-LIGHTTPD-send-file retain exact header spelling, URL encoding and trust policy. Recognized but unmatched mappings do not fall through to range processing. Missing/malformed mappings preserve exception/warning order and preceding headers.
Sending rereads chunk size when the original conditional does, captures maximum length after opening, and writes the string "0". False writes stop before checking connection_aborted; zero writes retry without advancing data. The original ignore_user_abort side effect remains.
Deletion runs even after 404/HEAD suppression or an open/write failure. Its existence probe and unlink read the current pathname separately, including when the probe replaces the file. A deletion exception supersedes a send exception and keeps it as previous.
Scoped finally cleanup releases output/file locals and temporary stat/date values before returning or throwing to the caller. This prevents native callback arguments retained by exception traces from extending otherwise completed local lifetimes. Persistent PHP ownership remains visible to Zend; no new unsafe Rust code is added.
Direct getters, boolean setters and the automatic ETag hash_file/base64 expression remain PHP operations. File and MIME support remain explicit dependencies; HeaderUtils is implemented in its own slice below.

The three new boundary files contain 57 cases and 173 assertions; that slice brought the supplemental suite to 851 cases and 2,283 assertions. The 76 original BinaryFileResponse cases remain unchanged and pass with 197 assertions in each backend.
Thirteen isolated CLI cases check partial/zero/false writes, aborts, output/file-open failures, exact cleanup calls, deletion exception chaining and live pathname replacement. Fourteen FPM exchanges check binary bodies, ranges, suffixes, 416, HEAD/204/404, sendfile mappings, temporary-file position, deletion, missing files and recovery in the same worker.
Each normal FPM worker now handles 178 requests per backend and autoload mode, followed by the existing four-request fallback pool. Real filesystem paths are canonicalized only in the new FPM fixture/expectations to account for macOS /tmp symlinks.
Restoring the previous routing fails 27 native-path cases; the other cases protect existing behavior. Independent implementation mutations to cleanup, temporary publication, chunk bounds, disposition truthiness/bytes, header receiver order, mixed numeric minimum, null ETag matching, zero data, chunk rereads, deletion, false-write short circuit and connection abort are rejected. A wrong native range offset also fails the actual FPM body comparison.
All mutations are restored before complete unchanged component, integration, normal/authoritative lifecycle and Rust quality gates. Existing tests, fixtures and expectation modules remain untouched.
Cookie and header helpers follow below; file/IP/session dependencies remain; HttpFoundation and MVC/DI remain incomplete. No performance gain is claimed.

## Cookie boundary

| Surface | Rust responsibility | Retained PHP or Zend boundary |
| --- | --- | --- |
| Construction | Name/attribute/prefix validation order, falsey path default and publication sequence | Constructor property promotion, scoped private calls, expiration/path writes and virtual withSameSite expression |
| Reserved names and attributes | Exact byte sets, case-sensitive prefix selection, secure/HttpOnly/domain/path constraints | Original exception classes/messages and direct protected-property reads |
| with methods | Validation, strict-empty path selection, SameSite normalization and expiration policy | Original clones, typed property writes, static return checks and direct value/flag copies |
| fromString | Delimiter traversal, PHP trim byte set, attribute allowlist, duplicates, boolean presence, Max-Age precedence/saturation and date/SameSite selection | URL decoding, numeric/date/PCRE codecs, namespace time and scoped late-static constructor |
| Expiration | Date-interface versus numeric/text selection, relative-date branch and positive timestamp policy | DateTime methods, date_parse/strtotime, timezone/DST-aware modify, transient references and PHP numeric conversion |
| Max-Age and cleared state | Checked arithmetic, zero guard and ordered property reads | Namespace time, PHP arithmetic on overflow/mixed values and original return type enforcement |
| Rendering | Byte-safe name escaping, empty-value deletion, attribute order and repeated virtual getter calls | URL/date codecs, namespace clocks and PHP getter signatures |

Constructor validation precedes expiration and path publication, which precede the virtual withSameSite call. The original RHS property-access expression remains intact: if the temporary clone's destructor throws, SameSite is not assigned, while earlier writes remain.
The constructor treats path "0" as falsey and uses "/"; withPath only substitutes a strictly empty string. Prefixes are case-sensitive, null secure flags remain eligible for automatic HTTPS defaults, and a domain of "0" is nonempty for __Host- validation.
Attribute validation allows equals, NUL and non-UTF-8 bytes as the original does; raw names additionally reject equals. Header parsing trims PHP's exact default byte set, decodes only name/value when requested, and does not treat quoted paths as escaped semicolon containers.
Boolean attributes are true by presence even when their text is "0" or "false". Unknown/raw attributes and invalid duplicate dates, Max-Age and SameSite values leave preceding valid values intact.
Max-Age has final precedence. Positive values saturate at PHP_INT_MAX; nonpositive values preserve past expirations, clamp future ones to now and turn session expiration zero into one. PCRE limits and error state remain observable.
Relative date parsing uses DateTimeImmutable at the namespace clock time with the configured timezone, retaining the DST offset in a repeated hour. Numeric strings and DateTimeInterface values keep PHP conversion and virtual method behavior.
The native arithmetic fast path uses checked integers; overflow falls back to PHP rather than wrapping or saturating getMaxAge. The original int return can still reject a positive overflowing float. Property reads occur before the clock and isCleared rereads expiration only after its zero guard.
Rendering does not cache repeated getters. A second getter may return a different value, including null for an already-selected domain/SameSite attribute. The value "0" remains a value, not deletion; name escaping only covers the original nine bytes.
Direct getters, secure/default coalescing, property promotion, create's new self factory, clones and assignments remain PHP engine operations. No Symfony public/protected signature, hidden persistent PHP ownership or unsafe Rust operation is added.

The new boundary file contains 38 cases and 91 assertions; that slice brought the supplemental suite to 889 cases and 2,374 assertions. The unchanged original Cookie suite has 151 cases and 297 assertions per backend.
Thirteen CLI scenarios use a controlled namespace clock to check Max-Age precedence/saturation, repeated-hour DST, arithmetic overflow, property/clock order, deletion dates and zero values. Eight FPM exchanges compare ordered Set-Cookie headers, binary encoding, HTTPS defaults, replacement, deletion, expiration, partial failure, HEAD and recovery.
At the Cookie slice, each normal FPM worker handled 186 requests per backend and autoload mode, followed by the existing four-request fallback pool. That isolated CLI set had 64 scenarios per backend and autoload mode, in addition to cold/warm kernel checks.
Restoring the preceding routing fails 13 native-path cases while the remaining cases protect reference behavior. Independent implementation mutations to clone lifetime, validation, path/SameSite normalization, publication order, trimming, duplicate attributes, saturation, relative dates, clock order, zero guards/values and repeated getters are rejected. Incorrect name escaping fails the real FPM header comparison.
All mutations are restored before complete unchanged component, integration, normal/authoritative lifecycle and Rust quality gates. Existing tests, fixtures and expectation modules remain unchanged. HeaderUtils and AcceptHeader follow below; the remaining file/IP/session helpers precede the full HttpFoundation gate; MVC/DI and performance remain unproven.

### Cookies with a date

Rust also [writes cookies](src/http_foundation/cookie/session.rs) that have a date or that delete an earlier cookie. It reads the clock only when PHP would. A replaced `time()`, `gmdate()` or `max()` function, as in tests with a fixed clock, and years after 9999 stay with PHP. A local comparison of 400,000 random cookies found the same text.

## HeaderUtils boundary

| Surface | Rust responsibility | Retained PHP or Zend boundary |
| --- | --- | --- |
| split | Empty-separator validation and scan/group sequence | Original preg_quote/preg_match_all expression, trim and captured match cleanup |
| groupParts | Ordered grouping, leaf selection, concatenation and explicit frame stack | Offset warning, substring codec and self-scoped unquote calls |
| combine | Foreach traversal, lowercase-name/value selection sequence and associative writes | Scoped strtolower/offset conversion, ArrayAccess coalescing and Zend array keys/references |
| toString | Strict true handling, traversal, ordering and separator framing | Original self::quote argument coercion, live references and current-item cleanup |
| quote | PCRE-result selection and quote framing | Original pattern and addcslashes codec |
| unquote | No additional policy beyond the engine operation | Original preg_replace and string return enforcement remain PHP |
| makeDisposition | Validation order, fallback selection, path/percent rules and extended filename framing | ASCII PCRE, rawurlencode, original exceptions and self-scoped toString |
| parseQuery | Exact delimiter splitting, NUL/leading-space policy, literal ampersands, hex/bracket reconstruction and output traversal | URL/hex codecs, scoped nested append, suppressed parse_str limits and Zend key conversion |

Grouping uses a vector of transient frames rather than recursive Rust calls. Empty groups, repeated separators, leaf concatenation and the falsey remaining separator "0" keep the original shapes. An empty quoted part still emits the PHP offset warning before producing its nested empty value. A 512-level case verifies every returned level.
The PCRE scanner and unquote expression remain the reference engine operations. Quote selection preserves configured-limit failure and the original dollar anchor, which accepts a token followed by a final newline. Native code does not substitute a different regular-expression grammar.
Combine preserves ArrayAccess get/string-conversion/exists/get order, null-as-true defaults, numeric/binary keys and duplicate replacement order. Rendering distinguishes true from other truthy values and rereads referenced entries when reached.
The current foreach value is released before converting the next item. PHP finally blocks release local associative values after failure; native callback arguments retained in an exception trace cannot keep fresh intermediate objects alive. Internal calls retain self scope, so subclass overrides of quote/unquote/toString are not substituted.
Disposition validates the type, ASCII fallback, percent and path restrictions in order. Empty fallbacks differ from "0"; differing binary filenames retain RFC 5987 percent encoding and the original quoting policy.
Query splitting supports multibyte and NUL separators. Literal NUL truncates a raw segment before key/value selection; decoded NUL truncates only the key. Only leading spaces are removed, preserving tabs and other bytes. Ignoring brackets retains empty keys and repeated values.
Normal parsing preserves literal ampersands under a custom separator, shields names with hex encoding, delegates bracket interpretation to parse_str and reconstructs names afterwards. Numeric keys, malformed brackets and PHP's arg_separator.input remain visible. Input count/nesting warnings stay suppressed only around parse_str; later hex-decoding warnings retain normal reporting.
The original unquote codec, construction prohibition and public/protected signatures remain PHP. No hidden persistent PHP owner, new dependency or unsafe Rust operation is introduced.

The two new boundary files contain 39 cases and 58 assertions; that slice brought the supplemental suite to 928 cases and 2,432 assertions. The 68 unchanged original HeaderUtils cases pass with 93 assertions per backend.
Thirteen CLI scenarios verify codec order, PCRE limits, max_input_vars, nesting limits, custom input separators, warning suppression, empty separators and decoder failures. Seven FPM exchanges cover Forwarded, Accept, quoted cache directives, Content-Disposition, query names, partial failure and recovery.
Wire expectations retain the original Request behavior: parsed query parameters can contain normalized underscores while getQueryString preserves dots; Accept rendering retains its original order and spacing.
At the HeaderUtils slice, each normal FPM worker handled 193 requests per backend and autoload mode, followed by four unchanged fallback-pool requests. That isolated CLI set contained 77 scenarios per backend and autoload mode, in addition to cold/warm kernel checks.
Restoring the previous routing fails ten native-path cases; remaining cases protect existing behavior. Independent implementation mutations to cleanup, warning suppression, true selection, PCRE limits, newline anchoring, disposition validation, grouping, NUL truncation, trimming and query reconstruction are rejected. Incorrect quoting fails the real FPM Accept response.
All mutations are restored before complete unchanged component, integration, normal/authoritative lifecycle and Rust quality gates. Existing tests, fixtures and expectation modules remain unchanged. AcceptHeader follows below; remaining file/IP/session helpers precede the full-component gate; MVC/DI, wider runtime support and measured performance remain open.

### Header map construction

`HeaderUtils::combine()` calls the same public helper as before. An ordinary Zend call frame validates `parts`, keeps the sensitive parameter attribute and checks both the namespace and the global `strtolower` binding on each call. A new PHP function can appear between calls. Disabled, replaced and namespaced functions still use scoped PHP evaluation.

Rust borrows packed argument rows and builds a temporary map for string keys and string, boolean or null values. Missing and null values become true. Zend lowercases keys, applies PHP numeric key rules and updates duplicates in place. Unsupported input drops the temporary map and returns null before any user callback. The existing scoped path then handles references, sparse rows, ArrayAccess and object conversion.

[Four additional tests](tests/HeaderMapTest.php) check order, copy-on-write, recursive conversion and failure recovery. A private implementation that retained a null value failed both the duplicate key test and iteration zero of the [JIT probe](integration/header-map.php). The correct probe ran 4,096 iterations per backend before and after preload.

Pinned PHP, the PHP adapter and the previous and current extension agreed on 16,384 sequences per CLI configuration with OPcache off, on and under tracing JIT. Each FPM run used 64 requests in a single worker, with and without preload. Dynamic loading produced the same digest. Separate checks compared direct and named calls on 8,192 inputs per mode with JIT off, tracing and function JIT. Invalid calls retained their original error types, messages and argument redaction.

The [preceding Linux build](https://github.com/taciclei/symfony/actions/runs/50448518294/job/155661277196) measured 149.9 ns for the extension and 133.9 ns for the pinned PHP source on the three-pair example. The local macOS arm64 comparison on PHP 8.5.6 used 11 alternating rounds of 18,000 operations. It measured 188.6 ns for pinned PHP, 182.0 ns for the preceding extension and 161.2 ns for the updated extension. The new build led PHP in 11 rounds and the preceding build in 11 rounds.

The full local five-round comparison used 3,000 operations per case. It measured 158.5 ns for this operation against 191.4 ns for pinned PHP and found 643 lower native medians across 647 cases. The strict local comparison exited with status 1. The cases without a gain were `inputInitial`, `readerTypes`, `limit empty`, `limit reset 16`.

## AcceptHeaderItem boundary

| Surface | Rust responsibility | Retained PHP or Zend boundary |
| --- | --- | --- |
| Constructor | Ordered attribute traversal and virtual setter invocation | Promoted value, typed setter coercion, live references and scoped local cleanup |
| fromString | Split/shift/combine/construction sequence | HeaderUtils, array_shift, offset coalescing and new self |
| __toString | Prefix capture, strict quality threshold, attribute selection and byte framing | Scoped private properties, PHP float-to-string codec and HeaderUtils formatting |
| setAttribute | Exact lowercase q selection | Original float cast, typed property or array assignment and static return |

Constructor traversal assigns the current value before its key and rereads referenced later entries. The virtual setter retains scalar/Stringable conversion and earlier writes if a later value is invalid. Discarded setter returns are released before the next attribute; a throwing temporary destructor stops traversal with the original partial state.
The factory preserves split, shift, combine and construction order. Empty input produces the original empty value, duplicate attributes retain HeaderUtils rules, flags coerce to strings, and subclass calls still construct the base class through new self.
Rendering reads private properties directly rather than virtual getters and captures the value/quality prefix before formatting attributes. Only quality values below one are rendered: NaN and positive infinity keep the omitted quality, while negative values and negative zero remain visible. The PHP codec preserves configured precision, including the current runtime's rendering of negative infinity as -IN at precision three.
Quality attribute selection is case-sensitive. Direct setAttribute calls with Q or a NUL-suffixed q remain ordinary attributes; parsed names still use HeaderUtils normalization. Float casts retain numeric-prefix, exponent, empty/invalid input and infinity behavior. Replacing an existing attribute releases its previous value at the PHP assignment boundary, including destructor exceptions.
Direct getters, simple setters, isset/coalescing and property promotion remain PHP engine operations. No public/protected Symfony signature, hidden persistent PHP ownership or unsafe Rust code is introduced. AcceptHeader collection matching, canonicalization and sorting are covered in the following slice.

The new boundary file contains 23 cases and 52 assertions; that slice brought the supplemental suite to 951 cases and 2,484 assertions. The 72 original AcceptHeader and AcceptHeaderItem cases remain unchanged and pass with 92 assertions per backend.
Seven isolated CLI cases verify empty input, factory sequence, conversion failures and replaced-attribute destruction. Six FPM exchanges verify formatting, configured precision, nonfinite values, collection sorting, partial failure and recovery in one worker.
At the AcceptHeaderItem slice, the normal worker handled 199 requests per backend and autoload mode, followed by the unchanged four-request fallback pool. That isolated CLI set contained 84 scenarios per backend and autoload mode. Normal and authoritative loading both run the same checks.
Restoring the preceding routing fails three native-path boundary cases and the factory CLI marker. Independent mutations to float casting, case sensitivity, thresholds, NaN selection, factory order, float formatting, setter-return lifetime and prefix capture are rejected. Omitting a selected quality also fails the existing FPM Accept wire comparison. Candidate implementation files are restored before the full component, integration and Rust quality gates; all committed tests, fixtures and expectation modules remain unchanged.

## AcceptHeader boundary

| Surface | Rust responsibility | Retained PHP or Zend boundary |
| --- | --- | --- |
| Constructor and fromString | Ordered item traversal, split/shift/create/index sequence and append | Virtual add, typed arguments, scoped locals, HeaderUtils, array_shift and new self |
| add and get | Publication/dirty order, exact lookup precedence, candidate filtering and selection sequence | Scoped property assignment, query construction, private helper calls and reset |
| filter | Snapshot traversal, predicate selection and selected-reference preservation | PCRE callback, original typed/untyped callback contracts and new self |
| sort and comparison | Dirty/cache guard, successful completion and specificity/quality/index precedence | Zend uasort/usort algorithms and PHP spaceship operators with original getter order |
| Canonical key | Null flags, ordered traversal, quoting selection and byte framing | Media parameters, ksort key semantics, PCRE/addcslashes, concatenation coercion and late getValue |
| Media parameters | Quality removal and result ownership | array_change_key_case preserves keys, collisions and reference containers |
| Matching and specificity | Wildcards, media consistency, first-slash splitting, parameter subsets and scores | Scoped getters/lowercase codecs, typed conversion and attribute count |

The collection preserves exact-key lookup before wildcard candidates. Canonical keys keep the item value's original case, sort normalized parameter names with Zend and quote only string values matching the original pattern. Stringable values retain direct concatenation behavior; they are not quoted by inspecting their later string conversion.
Canonical conversion visits referenced values when reached and reads the item value after formatting attributes. Null flags retain their key without an equals sign. Scoped cleanup releases fresh attributes when a later conversion or quality-removal destructor fails, even when exception traces retain arguments.
Filtering retains a snapshot of the array and copies selected reference containers. A later predicate can therefore replace an already-selected referenced entry before the filtered collection is constructed. It also preserves mutations to later entries while structural replacement of the source property does not replace the snapshot.
Add publishes the replacement before setting the dirty flag. A displaced item's throwing destructor leaves the new item visible and the previous sorted state unchanged. Sorting sets the completed state only after success; failed comparisons can be retried. Changing an item's quality alone does not invalidate the original collection cache.
Zend still performs sorting so comparator order, partial effects and reentrant mutations match PHP. Rust chooses the comparator stages and short circuits equalities in the original order. PHP spaceship comparison preserves nonfinite float behavior, including NaN; native code does not impose a total Rust float order.
Matching lowercases getter results through PHP, distinguishes media from non-media values and splits on the first slash. Universal wildcards also match non-media queries. A null range parameter returns immediately with the query's null comparison, preserving the reference implementation even if later parameters differ. Other parameter conversions read the query before the range.
Specificity retains the original subtype-first scoring, including */plain scoring as an exact subtype. Equal scores then use quality and index. Duplicate canonical keys preserve their array position while replacing the item and index.
The one-line implode renderer, direct lookup/accessors, first/reset and simple property reads remain PHP operations. HeaderUtils and AcceptHeaderItem use their preceding native slices. No public/protected Symfony API, hidden persistent PHP owner, new dependency or unsafe Rust code is added.

The two new boundary files contain 35 cases and 64 assertions; the combined supplemental suite contains 986 cases and 2,548 assertions. The 72 original AcceptHeader/AcceptHeaderItem cases remain unchanged and pass with 92 assertions per backend.
Twelve isolated CLI cases check exact sort/getter calls, nonfinite qualities, reentrant insertion, failure state, factory order, PCRE limits without JIT, pattern/array-conversion warnings, canonical keys and exact/specificity/tie selection. Eight FPM exchanges cover real Request negotiation, wildcard specificity, index ties, duplicates, canonical keys, warnings, sort failure and recovery.
Each normal worker now handles 207 requests per backend and autoload mode, plus the separate four-request fallback pool. The isolated CLI set contains 96 scenarios per backend and autoload mode. Normal and authoritative Composer loading run the same checks.
Restoring the preceding routing fails seven native-path boundary cases and the CLI native marker. Independent mutations to cleanup, indices, references, filtering, exact lookup, comparator/cache rules, quality removal, canonical sorting/flags/quoting, wildcards, slash splitting, parameter order, specificity and publication are rejected. Incorrect quoting also fails the new FPM canonical-key comparison. All candidate mutations are restored before full component, integration, lifecycle and Rust quality validation; every committed test, fixture and expectation module remains unchanged.
File/IP helpers, RequestStack and Session storage remain ahead of the full HttpFoundation gate. MVC/DI, wider runtime support and measured performance remain open.

## File boundary

`src/http_foundation/file.rs` owns File construction guards, basename selection, target directory policy, content failure selection, transfer sequencing and MIME lookup guards. PHP retains SplFileInfo state, filesystem operations, stream wrappers and the optional Mime component.

| Operation | Native policy | Retained PHP boundary |
| --- | --- | --- |
| Construction | Optional existence check before initializing SPL | is_file, FileNotFoundException and parent constructor |
| Name and target | Last separator selection, directory race checks, permission guard, null-name distinction and byte framing | Directory probes/creation, suppressed warnings, protected hooks, new self and SPL pathname normalization |
| Content | Strict false failure detection | file_get_contents, registered wrappers, virtual pathname and fresh error-path read |
| Move | Target selection, transfer result, permissions and result order | Scoped target ownership, rename, error handler try/finally, strip_tags, suppressed chmod and current umask |
| MIME and extension | Dependency guard and null-MIME short circuit | MimeTypes provider, original receiver/getter evaluation order, PHP return coercion and exception formatting |

Basename selection treats slash and backslash as separators without UTF-8 or locale assumptions. Empty names and the string "0" remain distinct from null. Target creation checks the directory again after a failed mkdir, preserving a concurrent creator's success. A file collision selects the original exception before reading the target name; a nonwritable directory fails separately.
Transfers select the protected target before installing the temporary error handler. The handler is restored even when the source getter or transfer throws; permissions are attempted only after success, using the original suppressed expression. A failed transfer reads the source path again when formatting the exception. Explicit PHP cleanup releases a fresh target even when exception traces retain callback arguments.
Content uses strict false comparison, preserving empty strings, "0" and arbitrary bytes. SPL still owns pathname normalization and NUL rejection. MimeTypes::getDefault is evaluated before getPathname for MIME guessing, while extension guessing invokes the virtual MIME getter before retrieving the provider. The Mime implementation remains a PHP dependency.

The new boundary suite adds 19 cases and 40 assertions, bringing the supplemental suite to 1,005 cases and 2,588 assertions per backend. All 49 original File/UploadedFile cases pass unchanged with 82 assertions. Seventeen isolated CLI scenarios compare directory probes, concurrent creation, warning suppression, permission masks, transfer failure/throw cleanup, exact exception text, binary reads and missing-Mime guards.
Seven FPM exchanges cover actual multipart uploads of binary, empty and "0" files, local test-mode moves, directory collisions, missing files and worker recovery. They exercise PHP's upload registration and move_uploaded_file through the existing UploadedFile API; UploadedFile-specific policy is covered below. Request/FileBag conversion, client paths, contents before/after movement and loss of upload validity are checked together.
Each normal worker now handles 214 requests per backend and autoload mode, plus the separate four-request fallback pool. The isolated CLI set contains 113 scenarios. Normal and authoritative Composer loading run the same checks.
Routing rollback and independent mutations cover existence guards, both separators, strict-false content selection, directory races, creation results, collision/write checks, empty names, target trimming, transfer results, permissions, MIME guards, target lifetime, error-handler restoration and provider evaluation order. All mutations are restored before complete component, integration, lifecycle and Rust quality validation. Existing committed tests, fixtures and expectation modules remain unchanged.
UploadedFile policy follows below; IP helpers, RequestStack and Session storage remain ahead of the complete HttpFoundation gate. MVC/DI and measured performance remain open.

## UploadedFile boundary

`src/http_foundation/file/uploaded.rs` owns upload initialization, validity guards, test/real transfer selection, error classes, message selection and the client-MIME dependency guard. `file/size.rs` owns size normalization, numeric-base selection, unit scaling and configured-limit policy.

| Operation | Native policy | Retained PHP boundary |
| --- | --- | --- |
| Construction | Ordered name/path/MIME/error publication, falsey defaults, slash replacement and parent existence guard | Promoted test mode, virtual getName, private typed assignments and File constructor |
| Validity | Private error and test-mode short circuits | Virtual pathname and PHP upload registration |
| Move | Virtual validity, fresh test-mode read, parent/real transfer choice and typed error selection | Parent method scope, protected target, move_uploaded_file, handler try/finally, suppressed permissions and explicit target cleanup |
| Messages | Success suppression, INI-limit selection and exact template choice | Self-bound size lookup, PHP division/sprintf and virtual filename, including templates without a filename placeholder |
| Client extension | Optional Mime dependency guard | Provider captured before the MIME getter, typed conversion and first-extension coalescing |
| Sizes | ASCII normalization, leading plus removal, hex/octal/decimal selection, suffix powers, checked scaling, zero/unlimited handling and read order | PHP intval/integer-cast codecs, ini_get and min comparison |

The constructor publishes the promoted test flag before the virtual name getter. A failing getter leaves earlier metadata intact; a later missing-path failure leaves newly assigned metadata visible while retaining the previous SPL pathname. The original full client path is derived from the raw name, independently of the basename override. The MIME string "0" retains the same default as null or an empty string.
Validity reads private error state rather than the public error getter and avoids the pathname/SAPI probe when the error or test mode decides the result. Move calls virtual isValid first, then reads test mode again so an override can change the transfer branch. Error selection reads the resulting private code and preserves every specialized exception, including unknown and zero codes after an overridden rejection.
Messages capture the error code before calculating the maximum and reading the filename. The filename getter is still called for templates without %s, preserving its side effects. A zero error returns an empty message without that getter. Self-bound getMaxFilesize ignores a subclass override.
Real transfers share File's native sequencing and retain PHP upload registration, protected target hooks, warning capture, finally restoration and suppressed chmod. A fresh target is released after a throwing source getter even when exception arguments remain visible.

The Size enum keeps integer and floating-point states distinct. Each power of 1024 uses checked integer multiplication; overflow promotes at the same step as PHP, and subsequent powers retain floating-point arithmetic. Native ASCII handling preserves byte strings, repeated plus signs, octal prefixes, hex digits and suffix-only unit selection. PHP numeric conversion remains necessary for prefix, exponent and overflow-cast semantics. PHP min is retained because mixed integer/float limits near PHP_INT_MAX have observable type selection; values are not flattened into a Rust floating-point comparison.

The two new boundary files add 59 cases and 80 assertions, bringing the supplemental suite to 1,064 cases and 2,668 assertions per backend. All 49 original File/UploadedFile cases remain unchanged and pass with 82 assertions. An additional local differential probe compares serialized values and types for 918 numeric-prefix/suffix inputs.
Twenty-two isolated CLI scenarios check real-transfer callback order, failure/throw cleanup, upload registration, MIME presence/absence, all message templates, zero/unlimited limits and mixed overflow types. The overflow configuration also checks PHP's startup warning. Eight FPM exchanges cover actual uploads, MAX_FILE_SIZE rejection, empty file fields, local test-mode transfers, unregistered files, unknown errors, client MIME and worker recovery; native frame markers distinguish initialization, validity, movement and extension lookup.
Each normal worker now handles 222 requests per backend and autoload mode, plus the separate four-request fallback pool. The isolated CLI set contains 135 scenarios. Normal and authoritative Composer loading run the same checks.
Routing rollback rejects thirteen native-path boundary cases. Twenty-eight implementation mutations check metadata publication, falsey defaults, path checks, validity/test guards, fresh mode reads, error classes/templates, self binding, unused filename calls, target lifetime, handler restoration, MIME guards, numeric bases, suffixes, integer overflow, subsequent float scaling, unlimited defaults and min result types. Publishing the path before a throwing name getter is rejected independently, and returning the wrong form-limit exception fails the new FPM response comparison. All mutations are restored before complete component, integration, lifecycle and Rust quality validation. Every committed test, fixture and expectation module remains unchanged.
IP helpers, RequestStack and Session storage remain ahead of the complete HttpFoundation gate. MVC/DI, broader runtime support and measured performance remain open.

## Cached IPv4 range checks

`IpUtils::checkIp()` now uses the [complete decision](#ip-range-decisions). This section describes the previous helper, which remains in the extension for older adapters.

For a warm IPv4 lookup, [Rust](src/http_foundation/ip/cache.rs) reads the existing PHP array and computes the visited keys. The first true result ends traversal. A single hit returns a string. Longer sequences retain the order of all visited keys, including duplicates and false results. After the call, PHP moves the entries to the end of the original array, preserving its copy-on-write behavior.

Passing the static cache by reference left a Zend reference wrapper on the property. The native request reader expects a plain array and had to fall back on subsequent reads. The new adapter borrows the cache by value and keeps the same lookup rules. The previous in-place entry point remains available for older adapters.

The lookup reads the entire required prefix before it changes the cache. An absent key, an entry holding a reference or a non-boolean value, or a range that needs conversion delegates to the regular PHP-scoped calls. Those calls still run validation, namespace hooks, pruning and destructors. IPv6 retains its codec and embedded-host checks. Keys over 96 bytes and lists of more than 64 items use the general implementation.

[Regression tests](tests/IpWarmLookupTest.php) check binary keys, snapshots, repeated ranges, mutation during conversion, referenced values and early termination. A separate 4,000-case comparison checked repeated results, exception types and messages, cache order and retained snapshots against pinned PHP. The digests matched with the previous extension, with this helper enabled or disabled, and with PHP 8.5.14 debug. The [public timings](PERFORMANCE.md#foundation-calls) cover two warm subnet queries and a request that expands `private_ranges`. They do not measure first-time subnet parsing.

The [network benchmark](benchmarks/request-network.php) compared the pinned PHP reference, the extension at [`f8474a3749`](https://github.com/taciclei/symfony/commit/f8474a37499efb7b18c2f8c78e2c64147a854b37) and the extension at [`fe3509ab0b`](https://github.com/taciclei/symfony/commit/fe3509ab0b40499baba6ad8fcf6c68a4cc95d967). The order rotated across 15 rounds of 3,000 calls on PHP 8.5.6 NTS, macOS ARM64, with OPcache. The new extension recorded lower median times than PHP on 39 of 39 cases. Values below are nanoseconds per call. The [full suite](PERFORMANCE.md#http-foundation) uses a separate run of 11 rounds of 2,500 calls.

| Operation | PHP | Previous extension | Current extension | Time saved vs previous extension |
| --- | ---: | ---: | ---: | ---: |
| `proxyTrusted` | 385.3 | 1,147.5 | 109.1 | 90.5% |
| `proxyClient` | 853.2 | 3,534.1 | 373.8 | 89.4% |
| `proxyHost` | 1,056.5 | 4,873.3 | 417.8 | 91.4% |
| `newProxyScheme` | 2,080.4 | 5,834.4 | 1,015.8 | 82.6% |

## IpUtils boundary

`src/http_foundation/ip.rs` and its `subnet`, `address` and `cache` modules own IP policy without storing PHP objects outside Zend-visible request state.

| Operation | Rust behavior | Retained PHP boundary |
| --- | --- | --- |
| checkIp | Colon-count family selection, scalar/list traversal, short circuiting and mapped-host fallback | Typed self calls, repeated Stringable conversion, scoped foreach value and namespace codecs |
| checkIp4 | Cache keys, strict mask spelling, bounds, literal-zero selection and binary prefix comparison | filter_var, ordered ip2long calls and private cache calls |
| checkIp6 | Availability policy, validation order, zero rules, ordered decoding and word masks | Extension/constant probes, suppressed inet_pton, unpack and warning/coercion fallback for unusual decoded words |
| isPrivateIp | Validation, embedded-host selection and private-range dispatch | Original ValueError text, typed self calls and unchanged PRIVATE_SUBNETS |
| Embedded hosts | Mapped/NAT64 prefixes, 6to4 offsets, Teredo inversion and falsey-result selection | inet_pton/inet_ntop and original nullable return coercion |
| anonymize | Limit priority, bracket/scope handling, family masks, byte-wise AND and framing | IP codecs, original operator errors for nonstrings and scoped string conversion |
| Cache | False/null distinctions, LRU refresh, pre-insertion threshold and key/reference-preserving slicing | Private static storage, typed return coercion, publication and finally cleanup |

Strict CIDR parsing uses checked integer arithmetic and permits arbitrary leading zeros without overflow. IPv4 `0` and `00` use different codec paths; IPv6 accepts literal `0` but rejects `00`. IPv4 preserves all three ordered ip2long calls and PHP's minimum-width binary formatting for signed values. IPv6 decodes both addresses before testing the arrays, and retains the lifetime of zero-mask temporaries before cache publication.
[Plain subnets](src/http_foundation/ip/native.rs) are decided in Rust without a PHP callback, including the IPv4 fallback of a mapped address. The check reads and refreshes the live `IpUtils` cache in the same order as PHP. Stringable ranges, unusual spellings, references to other cached values, pruning above 1,000 entries and codecs redefined in the namespace keep the scoped callbacks. A new address against `PRIVATE_SUBNETS` took 8.7 µs, compared with 74.5 µs in the previous extension and 15.2 µs in pinned PHP (best of 11 batches, three runs, PHP 8.5.6 on macOS arm64). In 240,000 randomized calls over four seeds, results, errors, warnings and cache contents matched pinned PHP.

### IP range decisions

`symfony_rust_ip_match()` decides a whole `checkIp()` call. It plans every step from the live cache or from the plain subnet code above, stops at the first match and then writes the decisions in PHP's order. It returns null before any write for a range that is not a string, an ambiguous spelling such as `010.0.0.0/8`, an IPv6 address that Rust cannot read, a cached value that is not a plain boolean, a key over 128 bytes, a call that would prune the cache, or a function redefined in the namespace. PHP then repeats the whole call. A host name or an incomplete IPv4 address never matches, so it is decided without a codec.

Values below are microseconds per call with an empty cache, as in the first check of a PHP-FPM request. They come from the best of 13 batches on PHP 8.5.6 NTS, macOS arm64, with OPcache and without JIT. The previous extension took the PHP path and matched its times.

| Request and ranges | PHP | Extension |
| --- | ---: | ---: |
| Public IPv4, `PRIVATE_SUBNETS` | 16.7 | 3.1 |
| Public IPv6, `PRIVATE_SUBNETS` | 22.3 | 3.8 |
| Mapped IPv4, `PRIVATE_SUBNETS` | 22.7 | 5.5 |
| Public IPv4, `PRIVATE_RANGES` | 5.4 | 1.2 |
| `10.0.3.7`, `10.0.0.0/8` | 0.71 | 0.38 |
| Proxied request, `PRIVATE_RANGES`, client address, scheme and host | 18.5 | 7.4 |

With a warm cache, the public IPv4 case takes 3.0 against 6.7 and the IPv6 case 3.7 against 7.3. A decision that already ends the cache is not written again. The first computed decision checks all the ranges, so a refused list costs little: three ranges with one ambiguous spelling take 8% more processor instructions than PHP alone, and an address followed by a `Stringable` 15% more.

The comparison covered 22.8 million random pairs of addresses and ranges with invalid spellings, objects, references and altered cache entries. Results, exceptions, warnings, cache order and pruning matched PHP without the extension. [IpMatchTest.php](tests/IpMatchTest.php) checks the cache after each family, refusal and pruning.

Mapped addresses alone receive checkIp's IPv4 fallback. Private-host extraction additionally recognizes the well-known NAT64 prefix, 6to4 and Teredo, while compatible IPv6 and local-use NAT64 retain their original treatment. PRIVATE_RANGES and PRIVATE_SUBNETS stay distinct and unchanged. Byte strings, null bytes and falsey codec outputs preserve their original exceptions and selection rules.
Cache pruning occurs only when the old count exceeds 1,000, before the new entry is stored. It preserves numeric keys and selected reference containers, publishes the replacement before displaced destructors run, and observes reentrant writes. PHP reference slots with finally cleanup prevent a fresh selected object from being retained by an exception trace when a destructor clears the cache and throws.
Anonymization checks negative limits before upper bounds, preserves bracket framing, removes the first scope suffix and distinguishes IPv4, mapped, compatible and ordinary IPv6 masks. Native byte-wise AND keeps PHP's shorter-string result; nonstring operands retain PHP's operator error.

The three new boundary files add 52 cases and 95 assertions, bringing the supplemental suite to 1,116 cases and 2,763 assertions per backend. All 174 original IpUtils cases remain unchanged with 193 assertions and the same optional alternate-IPv6-build skip. Twenty-six CLI scenarios compare codec order, warm/false cache hits, exact zero-mask spelling, missing-word warnings, temporary lifetime, embedded prefixes and binary mask output. Eight FPM exchanges cover trusted versus untrusted mapped proxies, private hosts, anonymization, failures, cache eviction, zero masks and recovery in the same worker.
Each normal worker now handles 230 requests per backend and autoload mode, plus the separate four-request fallback pool. The isolated CLI set contains 161 scenarios. Normal and authoritative Composer loading run the same checks.
Routing rollback rejects four native-path cases. Twenty-eight implementation mutations validate self binding, mapped fallback, cache order/threshold/references/lifetime, strict masks, codec order, signed prefixes, embedded offsets/inversion and anonymization. A wrong anonymization width is rejected by the real FPM wire comparison. All mutations are restored before the final suites. Every original and previously committed supplemental test, fixture and expectation module remains unchanged. RequestStack and Session storage remain ahead of the complete HttpFoundation gate; MVC/DI, broader runtime coverage and measured performance remain open.

## RequestStack boundary

This section records the initial implementation. Later changes cover [direct reads](#request-stack-reads) and [construction and removal](#request-stack-construction-and-removal).

`src/http_foundation/request_stack.rs` owns constructor traversal, count/offset selection, empty guards and session policy. Requests and their sessions stay in Zend-visible PHP state.

| Operation | Rust behavior | Retained PHP boundary |
| --- | --- | --- |
| Construction | Ordered array traversal and assignment to the current entry | Typed virtual push, scoped temporary and finally cleanup |
| Current and parent | Count-based offsets, temporary release and selection order | Fresh scoped property/offset reads, null coalescing and declared return types |
| Main and pop | Empty-stack short circuit before the selected operation | Plain offset read with its warning, namespace array_pop and private array state |
| Session | [Direct session selection](#request-and-stack-session-reads), captured request, presence and missing-session policy | Virtual methods, session factories, original exceptions and scoped cleanup |
| Push | No policy loop | PHP appends to the private array |
| [Reset](#format-registration-and-reset) | Clear the live Request format map before releasing the old one | Zend layout and lifetime checks, reflection property for autoload and references |

Construction appends even when invoked again and preserves partial writes when a typed or overridden push fails. Later referenced input entries stay live, while pushed requests retain the original value-assignment semantics. Current and parent selection uses count minus one/two rather than the last inserted key, preserving sparse and null entries.
Scoped property reads remain separate. A subclass can unset the private array in scope and supply __get; temporary arrays from the count read must be released before the indexed read. Main lookup preserves the undefined-offset warning, while current/parent use null coalescing. Pop retains namespace hooks, overloaded-property diagnostics, array references and Zend's internal array pointer behavior.
Session lookup does not call an overridden getCurrentRequest. It keeps the original request even when hasSession pops it and installs another request. A false hasSession skips the getter; both probe/getter exceptions release a popped request after unwinding, including when exception arguments remain visible. Reference slots with finally cleanup avoid retaining that request in callback arguments or hidden native state.

The new boundary file adds 12 cases and 42 assertions, bringing the supplemental suite to 1,128 cases and 2,805 assertions per backend. All six original RequestStack cases remain unchanged and pass with 15 assertions. Eleven CLI scenarios compare repeated magic reads, sparse/null offsets, warning text, overloaded pop, namespace hooks, partial failure and session capture.
Eight FPM exchanges use real HttpKernel/ControllerResolver calls with the same stack. They cover main/subrequest identity, parent selection, child exceptions, lazy and missing sessions, shared format reset, clone independence and recovery. StreamedResponse callbacks run after handle has emptied the stack; the kernel wrapper restores the request during output and removes it after both success and failure. Exact output and empty-stack metadata are compared in the same worker.
Each normal worker now handles 238 requests per backend and autoload mode, plus the separate four-request fallback pool. The isolated CLI set contains 172 scenarios. Normal and authoritative loading run the same checks. Routing rollback rejects four native-path cases. Fifteen implementation mutations validate traversal/reference semantics, offsets, guards, warnings, session selection and temporary cleanup; the wrong missing-session exception is rejected by the real FPM comparison. All mutations are restored before final validation.
Every original and previously committed supplemental test, fixture and expectation module remains unchanged. Session policy/storage and the remaining HttpFoundation dependencies follow before the component gate; MVC/DI and measured performance remain open.

## AttributeBag boundary

`src/http_foundation/session/attribute.rs` moves attribute isolation, debug selection and collection policy into Rust. An explicit ReadMode enum separates shared, isolated and debug reads. The existing PHP class and external DeepClone library remain the public and codec boundaries.

| Operation | Native policy | Retained PHP boundary |
| --- | --- | --- |
| Constructor and lookup | Debug/isolate precedence, missing/default selection, null-aware cache presence and mode dispatch | Promoted properties, scoped reads and the private isolated getter |
| Set | Compound-value detection, cloning before publication, cache invalidation and fresh debug selection | Typed assignment, private clone helper and scoped caches |
| All and replace | Ordered traversal, snapshot keys, partial writes and cache reset sequencing | Live reference slots, private/virtual calls and finally cleanup |
| Remove and clear | Attribute guard, isolated-value precedence, merge selection and reset order | Scoped unsets/assignments, namespace array_replace and mixed return type |
| Change reports | Skip guards, strict and serialized comparisons, publication before deprecation | PHP serialization, deprecation formatting and ordered temporary release |
| Clone and payload | Compound-value selection, inline payload selection and decode policy | External DeepClone functions, exact codec errors and NotInstantiableException handling |
| Direct operations | No policy loop | Initialization reference binding, name/storage access, count and the existing ArrayIterator wrapper |

Initialization keeps the supplied array reference and clears both caches with the original chained assignment. Missing attributes remain distinct from null values. Cached null payloads and isolated values remain hits. Removing a missing attribute does not clear stale isolated state; clear still merges that state, with numeric keys and references preserved.
An isolated set clones before publishing either stored or application values. Other writes remove the isolated cache before rereading debug, allowing a displaced destructor to change the mode. Replacement clears storage and both caches before virtual set calls, keeps later referenced inputs live and preserves partial writes after an exception.
All traverses snapshot keys. Isolated reads select current values through the private getter; debug payloads use the foreach value. New entries are not visited, and non-referenced replacement values do not replace the captured debug input. PHP reference slots preserve foreach temporaries and release partial output after a clone failure.
Reports skip null payloads and missing attributes, use strict comparison before serialization and publish changed payloads before calling deprecation. A throwing deprecation does not repeat on the next report. Old and current payloads retain their release order even when a callback clears the bag and throws. Selected remove/clear values are released after destructor exceptions, including when exception arguments remain visible.
The external codec stays PHP. Inline value payloads bypass decoding, while invalid codec results preserve the original array_key_exists and typed-return errors. Only NotInstantiableException is ignored while capturing debug payloads; other exceptions propagate. No public/protected Symfony API, dependency, unsafe operation or hidden persistent PHP owner is added.

The new boundary file has 18 cases and 60 assertions; all 44 original AttributeBag cases remain unchanged and pass with 84 assertions. Twenty-one CLI scenarios compare codec calls, exact errors, cache hits, live/snapshot traversal, partial writes, namespace merge hooks, report comparisons and destruction order. The supplemental suite contains 1,146 cases and 2,865 assertions per backend.
Eight FPM requests use real Session and NativeSessionStorage instances with a private file directory and a session cookie. They verify persistence across isolated reads and writes, shared debug reports during save, clone failure after a partial replacement, removal, clear and recovery. Strict-mode identifiers rotate after empty sessions are removed; other requests retain the identifier. The same worker handles all exchanges, and each session closes before the next request.
Normal and authoritative autoload modes compare the same expectations. Each normal worker now handles 246 requests per backend and autoload mode, plus the separate four-request fallback pool. The isolated CLI set contains 193 scenarios. Thirty-one implementation mutations validate routing, mode selection, cache presence, publication/reset order, virtual writes, snapshot/live reads, cleanup, comparison and codec errors. The persisted-session FPM check rejects saving the original application object instead of its clone. All mutations are restored before final validation.
Every original and previously committed supplemental test, fixture and expectation module remains unchanged. FlashBag, AutoExpireFlashBag, SessionBagProxy, Session and storage handlers follow before the full HttpFoundation gate. MVC/DI, broader runtime support and measured performance remain open.

## FlashBag and AutoExpireFlashBag boundary

`src/http_foundation/session/flash.rs` implements flash-message selection, consumption and expiration policy. The existing PHP classes retain their signatures and session storage references.

| Operation | Native policy | Retained PHP boundary |
| --- | --- | --- |
| Automatic initialization | Select new or empty display, publish display before resetting new | Original reference binding, scoped offset writes and destructor behavior |
| Has and peek | Key presence, fresh truthiness and default selection | Scoped property reads, virtual has and malformed-array diagnostics |
| Automatic peekAll | Missing display versus present values, including null | Fresh property reads and array return enforcement |
| Get | Virtual presence, automatic bag's extra isset guard, capture before removal | Scoped reads/unsets and finally cleanup |
| All | Capture before clearing, failure short circuit | Normal virtual peekAll, automatic direct display access, scoped reset and cleanup |
| Direct operations | No policy branch or loop | Name/storage access, reference binding, append, array cast/set, namespace array_keys and virtual clear delegation |

Presence uses key existence followed by the value's PHP truthiness. Null, false, empty arrays and falsey scalars remain in storage after a failed get. Numeric and binary keys, nested references and object identity remain intact. Scoped reads are separate, and temporary arrays are released before the next read; magic getters, destructors and warnings therefore remain observable.
Peek and get call virtual has before reading current state. Only the automatic bag uses isset after that call; a normal bag with an overridden has still reads and removes a null entry before its array return type fails. Truthy scalar entries are likewise consumed before the original return error. Normal all calls virtual peekAll and stops before clearing if that call fails. Automatic all reads display directly, preserving new messages and original missing-offset warnings.
Automatic initialization retains its reference binding before native policy runs. New messages are assigned to display before new is cleared, including when display destruction changes new or throws. Missing new selects an empty display, while a present null remains null. Unrelated storage keys and partial writes survive unchanged. PHP retains array_key_exists only for malformed non-array values so the original engine error is raised.
Selected messages remain in visible PHP reference slots until normal return or finally cleanup. An indirect-write warning or a destructor exception releases temporary messages even when exception arguments are retained. No new Symfony public/protected API, dependency, unsafe operation or persistent native PHP owner is introduced.

The new boundary file has 18 cases and 83 assertions; all 25 original flash-bag cases pass unchanged with 60 assertions. Fourteen CLI scenarios compare fresh magic reads, temporary destruction, exact typed errors, warning order, namespace keys and cleanup. The supplemental suite now contains 1,164 cases and 2,948 assertions per backend.
Fourteen FPM requests use real Session/NativeSessionStorage files and cookies: seven requests for each bag type. They compare immediate versus next-request display, expiration of unread messages, consumption, empty groups, virtual-hook failure and subsequent recovery. An ordinary session attribute keeps the same session identifier across the sequence, and every request closes storage before the next one.
Normal and authoritative loading run the same expectations. Each normal worker now handles 260 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 207 scenarios. Twenty-two implementation mutations cover routing, truthiness, key presence, read/publication/reset order, guards, virtual calls, errors and cleanup. The persisted-session FPM comparison rejects a get operation that leaves a consumed message in storage. All mutations are restored before final validation, and every previously committed test, fixture and expectation module remains unchanged.
SessionBagProxy, Session and storage handlers follow before the complete HttpFoundation gate. MVC/DI, broader runtime coverage and performance measurements remain open.

## SessionBagProxy boundary

`src/http_foundation/session/proxy.rs` implements reporter selection and proxy usage/initialization policy. The final PHP proxy class retains its existing interfaces and shared data/counter references.

| Operation | Native policy | Retained PHP boundary |
| --- | --- | --- |
| Construction | Null reporter versus first-class callable selection | Promoted/scoped assignments, reference binding and callable creation in PHP scope |
| Usage | Increment before reporting, reporter guard and nonnegative threshold | Typed reference increment, scoped reads and zero-argument invocation |
| Get bag | Report before selecting the current bag | Scoped property read and original interface return type |
| Empty | Missing/null short circuit, usage sequencing and fresh empty selection | PHP isset/empty operations and repeated virtual storage-key calls |
| Initialize | Report, bind, then initialize the current bag | Exact by-reference offset assignment and scoped by-reference method call |
| Direct forwarding | No policy branch | getName, getStorageKey and clear retain their direct PHP delegation |

Usage increments through the original PHP reference. Null becomes one, negative counters suppress callbacks until they reach zero, and overflow preserves the original typed-reference error without changing the counter. A null reporter still counts usage but skips further reporting reads. Callable conversion preserves Closure identity, private callable scope and magic callable argument lists. Reporter return values are discarded before selecting the bag; exceptions stop the operation at the same point.
Callbacks can reconstruct the proxy and replace its bag, data and counter references. Get reads the current bag after reporting. Empty selects the storage key once for isset and again after reporting, preserving missing/null short circuits and PHP truthiness for other values. Clones and separate proxies continue sharing the external counter reference.
Initialization reports before selecting the storage key, then binds the supplied array before calling the current bag. A displaced destructor can install another bag, which receives the initialization call. Key/reporting failures skip binding; binding or initialization failures keep prior effects and reference identity. Rebinding a proxy to another input array does not rewrite the previous storage array.
No public/protected Symfony API, dependency, unsafe operation or hidden persistent PHP ownership is added. Typed increments, reference binding and scoped engine operations remain PHP boundaries rather than approximations of PHP errors or reference rules.

The new boundary file has 41 cases and 134 assertions. There is no separate upstream SessionBagProxy test file; all 39 original Session cases pass unchanged with 59 assertions. Sixteen CLI scenarios compare exact overflow/uninitialized-property errors, private/magic reporters, typed external counters and failure/destruction order. The supplemental suite contains 1,205 cases and 3,082 assertions per backend.
Eight FPM requests use a real Session with a third registered bag, NativeSessionStorage, a private file directory and a session cookie. They verify shared usage counts, suppression below zero, nested callbacks, a throwing callback followed by recovery, missing proxy data, array rebinding and the subsequent persisted state. The same worker and session identifier serve the sequence, and every request closes storage.
Normal and authoritative loading compare the same expectations. Each normal worker handles 268 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 223 scenarios. Routing rollback and twenty-one implementation mutations validate reporter conversion, increment/guard/selection order, truthiness, reference binding, callback arguments and exact engine errors. The FPM comparison rejects suppression at index zero. All mutations are restored before final validation. Every previously committed test, fixture and expectation module remains unchanged.
Session and storage handlers follow before the complete HttpFoundation gate. MVC/DI, broader runtime support and measured performance remain open.

## Session boundary

`src/http_foundation/session/runtime.rs` implements construction sequencing, usage guards, empty traversal, invalidation, save policy, identifier comparison and bag selection. State remains in the original PHP Session class and its Zend-visible properties.

| Operation | Native policy | Retained PHP boundary |
| --- | --- | --- |
| Construction | Default selection, attribute publication, name lookup and ordered virtual registration | Concrete object creation, typed/scoped assignments, reference captures and first-class callable creation |
| Usage and metadata | Increment/report sequencing, nonnegative guard and fresh metadata selection | Typed reference increment, private property reads, zero-argument reporting and virtual storage calls |
| Empty | Started guard and by-reference traversal with PHP truthiness | Virtual isStarted and scoped by-reference data acquisition after reporting |
| Invalidate | Clear before virtual migration | Original clear/migrate calls, destroy flag, lifetime and return coercion |
| Save | AttributeBag guard, report before fresh storage selection | Literal PHP instanceof without autoload, private attribute binding and virtual report/save calls |
| Identifier | Strict comparison before a fresh setter call | Typed getId/setId calls and scoped storage reads |
| Bag lookup | Lookup, method-existence guard and unwrap/plain selection | Namespace method_exists, reference-visible local bag, PHP visibility and declared return type |
| Direct forwarding | No policy branch | Attribute access, iterator construction, count, storage forwarding, proxy construction/reference binding and getUsageIndex remain direct PHP engine operations |

Constructors preserve the supplied objects, publish the attribute before asking its name and register attributes before flashes. Exceptions keep the same partial state. Callback tables use a reference slot and are cleared in finally, so exception arguments do not extend the lifetime of omitted default bags. Explicitly supplied arguments retain PHP's original exception-trace ownership. The native call owns a temporary copy of the callback table across reentrant calls.
Usage remains a reference shared with all registered proxies. Negative values suppress reporting until zero; null reporters still count. Reentrant reporters can select replacement storage, perform nested usage or initialize previously unset data. Empty acquires its data after reporting and reuses the existing Zend reference cursor; Rust introduces no new unsafe operation. Save preserves the private attribute binding even when subclasses declare a property with the same name. Reporter and clear exceptions prevent later storage operations.
Namespace hooks can replace the local bag by reference before unwrapping. Visibility failures, invalid return values, magic properties, overflow and uninitialized-property errors retain the PHP error and destruction order. PHP retains instanceof, typed increments, callable scope, object construction and scoped operations rather than recreating engine diagnostics in Rust. No public/protected Symfony API, dependency or persistent hidden PHP ownership is added.

The 39 original Session cases pass unchanged with 59 assertions. The new boundary file adds 27 cases and 93 assertions; the supplemental suite contains 1,232 cases and 3,175 assertions per backend. Eighteen isolated CLI scenarios compare exact errors, namespace hooks, magic properties and exception lifetimes. Routing rollback rejects sixteen native-path cases. Twenty-four implementation mutations check default selection, publication order, usage guards, fresh reads, invalidation, save guards, bag selection and engine errors; the FPM comparison also rejects skipped isEmpty usage.
Eight FPM exchanges use NativeSessionStorage, private files and a session cookie. They verify lazy start, shared counts, negative suppression, nested/throwing reports, real data/flash persistence, identifier rotation on invalidate, clearing and recovery. Each request saves and closes storage. The same worker handles the sequence, and the identifier changes only on invalidation.
Normal and authoritative loading compare the same expectations. Each normal worker handles 276 requests per backend and autoload mode, plus the separate four-request fallback pool; the isolated CLI set contains 241 scenarios. Every original and previously committed supplemental test, fixture and expectation module remains unchanged. Metadata, storage handlers and remaining helpers follow before the complete HttpFoundation gate; MVC/DI, broader platform support and measured performance remain open.

## Reading attributes in a started session

For an exact Session with started NativeSessionStorage or MockArraySessionStorage, [Rust](src/http_foundation/session/runtime.rs) looks up the current attribute name in the storage registry. Only a registered SessionBagProxy with a null usage reporter and the same referenced counter as the session qualifies. A separate counter or a possible integer overflow uses the original proxy method. Each call checks the live registry. The extension stores no session values between calls.

PHP increments the shared usage count and checks the returned interface. An ordinary AttributeBag reads from its PHP array and distinguishes an absent key from a stored null. Isolation and debug bookkeeping, virtual lookups, usage reporters and initialization continue through the scoped paths. [Warm session tests](tests/SessionWarmReadTest.php) cover replacement, usage counts, an overridden lookup and both concrete storage layouts.

A focused run on macOS arm64 with PHP 8.5.6 and CLI OPcache used 15 rounds of 5,000 calls, alternating backend order. A read from an existing in-memory session took 250.4 ns in pinned PHP, 277.6 ns on the branch without the extension and 260.5 ns with Rust. The extension recorded a lower time than pinned PHP in 3 of 15 rounds. This does not establish a consistent speedup over PHP. The [preceding run](https://github.com/taciclei/symfony/blob/8f79f3e48029bb5705235bf1aa83c6b6ff352669/rust/PERFORMANCE.md#foundation-calls) had measured 2,789.8 ns with Rust. The two runs used different iteration budgets and host load. The [regular report](PERFORMANCE.md#foundation-calls) keeps all three backends and the slower cases.

### Reusing session property positions

[The Rust reader](src/http_foundation/session/layout.rs) resolves the six property positions on the first eligible read. Zend checks the declaring class and the availability of a backed value. Rust checks alignment and bounds against the current object's property table. Each request starts and ends with empty caches. The caches contain class identities and indexes only. A new storage class requires a new lookup. Every read checks the current object for lazy initialization and the selected slots for undefined values.

[The registry lookup](src/http_foundation/session/runtime.rs) reads the current storage, proxy, reporter, shared counter and bag. A registration change is visible on the next access. A counter belonging to another session, an active reporter or an unsupported object still selects the scoped PHP method. On PHP 8.5.6, the 107 session tests passed with the JIT disabled and with tracing JIT, and the extension passed the same tests on a PHP 8.5.14 debug build. A local control that always returned the original attribute bag failed three of the four warm read tests.

The [session workload](benchmarks/component-calls.php) reads an existing attribute from `MockArraySessionStorage`. An 18-round run on PHP 8.5.6 with CLI OPcache rotated all three implementations through each position six times. Each sample used 10,000 calls in a fresh process. A separate [component report](PERFORMANCE.md#foundation-calls) records the branch without the extension as a third backend alongside pinned PHP and the current extension.

| Implementation | Median per read | Time saved by the current build | Rounds won by the current build |
| --- | ---: | ---: | ---: |
| [Pinned PHP](https://github.com/taciclei/symfony/commit/42c5c3beede03d0783a2d9d49161a53ca8957fcd) | 228.51 ns | 13.54% | 18/18 |
| [Previous extension](https://github.com/taciclei/symfony/commit/8f09417e4699b0fa3c2b32e3eb1b265224299d70) | 243.46 ns | 18.85% | 18/18 |
| [Current extension](https://github.com/taciclei/symfony/commit/84b1bc29e89f58c74411c0169d1ad5a0c34d27fe) | 197.57 ns | — | — |

## Session callbacks and exception lifetimes

The PHP adapter exposes the live bag in its callback table under `current`. Rust reads it only after the method check and destruction of the temporary result. A namespace hook can replace the binding. Unwrapping stays in a zero-argument PHP closure so a private method error has the same scope as Symfony. The `finally` block clears the table. Passing the object as a separate callback parameter retained it in the exception trace during development. Older PHP adapters that provide the `bag` callback still work with this release.

The capability test and the call on a session handler each read the property once. The result can change between these reads when an application implements `__get`. In particular, the second object may expose `validateId` or `updateTimestamp` without implementing the optional interface. PHP closures read the receiver when the operation runs. A throwing receiver is released even when the exception and its arguments remain visible.

The PHP and Rust paths also share the legacy DBAL operations, Predis scan call, file error handlers and late-bound cookie and request construction. The host checks re-read the proxy configuration after reading lazy bags. Doctrine handles the schema calls in PHP.

A local reflection comparison covered the 14 PHP classes changed across the URL and adapter updates. Both modes matched the pinned signatures of 239 declared public or protected methods, along with property and constant metadata. The targeted storage, proxy and session checks passed 111 cases and 454 assertions with PHP alone, with Rust and with the preceding PHP adapters on the new extension. Reversing the wrapper decision caused two errors in the unchanged session boundary tests. A separate check with `zend.exception_ignore_args=0` verified two reads and immediate release for throwing validation and timestamp handlers. Both modes also passed 133 CLI cases covering session access, proxies, PDO schema selection, core handlers, Redis and cookies.

The local PHPStan comparison covered the 74 modified PHP source files against `42c5c3beed` using the repository comparator, the same analysis dependencies and relative paths. It reproduced 33 additional diagnostics on `3306526309` and found zero additional diagnostics with these changes. The full GitHub job analyzes more files and uses its own dependency installation.

### Session and request comparison

The focused local run used PHP 8.5.6 on macOS ARM64 with CLI OPcache. Eleven groups of fresh processes alternated execution order. Each included 100 warm-up calls and verified the results. Session lookups used a storage override that returned a fixed plain or wrapped bag. Each process measured 75,000 calls for the first four cases and 10,000 calls for cookie parsing and request construction. Times are medians in nanoseconds per operation.

| Case | Pinned PHP | Rust at `3306526309` | Current Rust | Faster than PHP |
| --- | ---: | ---: | ---: | ---: |
| Session, plain bag | 111.8 | 689.7 | 600.1 | 0/11 |
| Session, wrapped bag | 120.3 | 706.4 | 674.0 | 0/11 |
| Request host | 452.4 | 329.8 | 352.0 | 11/11 |
| Scheme and authority | 1519.2 | 400.9 | 421.6 | 11/11 |
| Cookie parsing | 1171.4 | 5103.1 | 5189.8 | 0/11 |
| Request creation | 3311.7 | 18874.0 | 18782.0 | 0/11 |

Compared with the preceding extension, the plain lookup saved 89.5 ns and the wrapped lookup saved 32.4 ns. Host and authority reads each cost around 22 ns more with the explicit trust-policy recheck through the accessor. Both checks are necessary because a lazy bag can change proxy configuration during a read. Cookie parsing also measured higher than the preceding extension in this sample.

Compared with pinned PHP, the extension was faster at reading the host and assembling the authority. Both session lookups, cookie parsing and request construction were slower. These probes are separate from the strict 120-case comparison. In the strict run with seven rounds of 10,000 calls, 105 of 120 scenarios had lower medians. The following cases still lack a measured gain.

`stack empty`, `one attribute`, `virtual attribute`, `virtual expression`, `stackMain0`, `stackMain1`, `stackMain32`, `popEmpty`, `stackCreateEmpty`, `limit reset 4`, `limit reset 16`, `limit reset 64`, `map 1`, `virtual 1`, `virtual 2`.

## MetadataBag boundary

`src/http_foundation/session/metadata.rs` implements creation guards, clock fallback, timestamp publication order, update thresholds and lifetime selection. Metadata remains bound to the original PHP array.

| Operation | Native policy | Retained PHP boundary |
| --- | --- | --- |
| Initialize | Created-key isset semantics, last-used/clock/read order, threshold decision and conditional update | Original array reference binding, scoped property/offset access and private stamp call |
| Clock | Null fallback to the namespace time function | Direct ClockInterface/DateTime calls, virtual timestamp method and temporary release |
| Elapsed time | Checked integer subtraction, float promotion on overflow and integer/float comparison | PHP subtraction only for non-integer operands, preserving conversions, warnings and exact errors |
| Stamp | Clock selection, timestamp publication before lifetime selection and explicit/configured/INI precedence | Original chained typed assignment, global INI lookup/cast and scoped array write |
| Direct operations | No policy branch | Promoted constructor state, getters, name setter, clear and private stamp forwarding |

Initialization publishes the array reference before testing creation state. A created key containing false, zero or an empty array remains present; null follows creation. Last-used is copied before invoking the clock. The comparison reads the original input array after the clock, while publication uses the current metadata property, which a callback can rebind. Threshold reads follow subtraction, preserving changes made by a clock or a PHP warning handler.
The Elapsed enum keeps integers exact beyond the float precision boundary. Overflow promotes the subtraction to a float instead of wrapping or saturating. Non-integer operands keep the original PHP operator; numeric strings, partial numeric strings, nonfinite floats, missing offsets and invalid objects retain PHP results, warnings and failure order. Namespace time hooks remain visible, while the INI lookup stays global.
Stamping retains the original right-to-left chained assignment. Typed external references can coerce the updated value before it reaches the created value; individual Rust writes would change this behavior. Explicit and configured zero lifetimes are valid selections. Timestamp publication occurs before lifetime lookup, so a later lookup failure preserves the same partial state. Clones share bound metadata but retain their separate last-used value.
Callback maps and temporary operands use Zend-visible reference slots with explicit cleanup. Exceptions preserve temporary release, including a destructor that throws while an earlier error is unwinding. Clock and DateTime temporaries retain PHP's release order. No public/protected Symfony API, unsafe operation or persistent hidden PHP ownership is added. The isolated test runtime adds psr/clock 1.0.0 as a dev dependency, matching the interface already required by the Symfony root package; PSR Clock remains PHP.

The 12 original MetadataBag cases pass unchanged with 29 assertions. The new boundary file adds 33 cases and 98 assertions; the supplemental suite contains 1,265 cases and 3,273 assertions per backend. Twenty CLI scenarios compare numeric conversions, exact errors, namespace hooks, warning callbacks and exception lifetimes. Routing rollback rejects twenty-five native-path cases. Twenty-three implementation mutations verify the native path, reference binding, presence guards, integer precision, overflow, threshold boundaries, fresh reads, publication order and lifetime selection. The FPM gate rejects a strict comparison that skips an update exactly at the threshold.
Eight FPM exchanges use NativeSessionStorage, a controlled PSR clock, private files and a session cookie. They verify persisted timestamps, updates before/at the threshold, a backward clock, explicit zero lifetime, actual identifier regeneration with a new lifetime, a failing clock followed by recovery and the next request's stored state. The same worker serves the sequence, and every request closes storage.
Normal and authoritative loading compare the same expectations. Each normal worker handles 284 requests per backend and autoload mode, plus the separate four-request fallback pool; the isolated CLI set contains 261 scenarios. Every original and previously committed supplemental test, fixture and expectation module remains unchanged. Session utilities, storage handlers and remaining helpers follow before the complete HttpFoundation gate; MVC/DI, broader platform support and measured performance remain open.

## SessionUtils boundary

`src/http_foundation/session/cookie.rs` implements header traversal, byte matching, last-cookie selection and ordered removal/reissue. The original public PHP signature and sensitive session identifier remain unchanged.

| Operation | Native policy | Retained PHP boundary |
| --- | --- | --- |
| Prefix construction | Run both codecs before acquiring headers | Original global sprintf and namespace urlencode calls |
| Traversal | Array snapshot with live referenced entries; ordered visitor and iterator lifetime | Scoped foreach for objects/iterators and invalid-input warnings |
| Matching | ASCII-insensitive Set-Cookie prefix; exact name/identifier bytes at offset 11 | Namespace overrides and global engine coercion/errors for non-string headers |
| Selection | Last matching name wins; only exact identifier plus semicolon is removed | Nullable string return coercion, including repeated Stringable conversion |
| Emission | Remove the cookie header only after a non-null selection; preserve other cookies in order | Namespace header_remove and header calls, with replace=false |
| Lifecycle | Zend-visible slots, sensitive native argument and scoped cleanup | SAPI state, destructor behavior and exception diagnostics |

The CookieMatch enum ties each predicate to its function, callback and strict result. Separate request-local caches preserve PHP's three independent call sites: a namespace function introduced later affects only a predicate that has not resolved yet. Normal strings are compared as bytes in Rust; UTF-8 conversion is not required. Non-string values retain each original engine conversion, and short headers retain offset errors when namespace hooks force the later comparison.
The selected value may differ from the removed identifier: an older cookie that is last for the same name is returned and reissued. A matching name with no semicolon is also retained. Replacing the source during a callback does not replace the active array snapshot, while references to later entries remain live. Iterator keys are not evaluated. Temporary iterators are released before removal, and cleanup retains the original partial effects when conversion, iteration, emission or a destructor throws.
The native callback table is marked SensitiveParameter, so the additional native stack frame masks captured session data. No public/protected Symfony API, dependency, unsafe Rust operation or hidden persistent PHP ownership is added.

The new boundary file adds 27 cases and 118 assertions; the supplemental suite contains 1,292 cases and 3,391 assertions per backend. Twenty-six CLI scenarios compare namespace hooks, late function resolution, invalid inputs, strict results, errors, warnings, iterator lifetime and Stringable conversion/destruction. Routing rollback rejects twenty native-path cases. Twenty implementation mutations verify the native path, matching, last-cookie selection, preservation, sensitive arguments, function caches, strict comparisons, iterator keys/release, URL encoding and reissue flags. The FPM gate rejects replacing earlier cookies during reissue.
Eight FPM exchanges compare actual cookie headers and an unrelated header in one worker. Duplicate paths, a retained old identifier, case-sensitive names, URL encoding, namespace overrides, request-local cache reset and repeated calls keep the same results. Normal and authoritative Composer loading compare the same expectations.
Each normal worker handles 292 requests per backend and autoload mode, plus the separate four-request fallback pool; the isolated CLI set contains 287 scenarios. Every original and previously committed supplemental test, fixture and expectation module remains unchanged. Storage handlers and remaining helpers follow before the complete HttpFoundation gate; MVC/DI, broader platform support and measured performance remain open.


## NativeSessionStorage activation and regeneration

`src/http_foundation/session/storage.rs` implements start/regenerate guards and sequencing. The PHP session engine still owns session IDs, cookie emission, serialization and handler execution.

| Operation | Native policy | Retained PHP boundary |
| --- | --- | --- |
| Start guards | Already-started return, strict active-status rejection, cookie/header short circuit | Scoped property reads, namespace session_status/filter_var/headers_sent, original diagnostics |
| Cookie validation | Truthiness, proxy/files selection and invalid-ID replacement order | Global cookie lookup, virtual handler name, original PCRE call and engine ID creation/assignment |
| Activation | Require a truthy session_start result before virtual loadSession | Session engine, PHP subclasses and partial state on failure |
| Regeneration | Inactive/header guards, nullable lifetime selection, save/change/restart order and conditional metadata stamping | Original loose INI comparison, virtual save/start, scoped metadata selection and session_regenerate_id |
| Lifetime | Request-local Zend-visible callbacks and cookie references; explicit cleanup | Original return coercion, exception chains and destructor behavior |

Status comparison stays strict: a namespace function returning the string "2" does not report an active PHP session. Falsey cookie values skip handler access entirely. Truthy cookies are checked only for proxy handlers named files. The original PCRE call preserves namespace hooks, non-string coercion, error state and configured limits, including the final-newline behavior of the original pattern.
A failed session_start never loads bags or publishes storage flags. A subclass load failure retains its partial state; PHP may already have activated the session. Regeneration saves before changing cookie lifetime and restarting. A false virtual start result is ignored as before. Metadata is selected after restart, and stampNew receives no arguments. The PHP method applies the original bool return contract to the session_regenerate_id result.
Native callback arguments are sensitive, and temporary cookie/header values are cleared in PHP scope. Exceptions do not retain additional captured state through the native frame. No public/protected Symfony API, dependency, unsafe Rust operation or hidden persistent PHP ownership is added.
Bag management, load/save and configuration are covered in the following sections. Direct property access, forwarding and engine operations remain PHP boundaries; the complete HttpFoundation gate remains open.

The new boundary file adds 35 cases and 116 assertions; the supplemental suite contains 1,327 cases and 3,507 assertions per backend. The 22 original NativeSessionStorage cases remain unchanged with 46 assertions. Sixteen CLI scenarios compare uninitialized properties, invalid cookies, PCRE limits, temporary return values, exact errors, exception chains and object release. Routing rollbacks reject sixteen start cases and eight regeneration cases. Twenty-three implementation mutations verify guards, strict comparison, proxy selection, ID generation, loading, lifetime order, virtual return handling, stamping, sensitive arguments, return coercion and cleanup. The FPM gate rejects an inverted destruction flag through the actual session files.
Nine FPM exchanges compare emitted identifiers, cookie paths and expiration, persisted counts and metadata, retained/deleted old session files, empty saves, malformed incoming IDs and recovery. A load failure leaves PHP active with storage not yet started; getBag attaches the existing session without restarting it. A session started externally follows the same recovery path after the expected start error. Normal and authoritative loading compare the same states in one worker.
Each normal worker handles 301 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 303 scenarios. Every original and previously committed supplemental test, fixture and expectation module remains unchanged. Remaining storage operations, handlers and helpers follow before the complete component gate; MVC/DI, broader platform support and measured performance remain open.

## NativeSessionStorage bag loading and persistence

| Operation | Native policy | PHP/Zend boundary |
| --- | --- | --- |
| registerBag | Started guard and assignment selection | Scoped name lookup and typed property assignment |
| getBag | Presence, active/started guards, lazy load/start sequence and fresh lookup | Scoped reads, virtual calls and SessionBagInterface return contract |
| clear | Snapshot traversal, global reset and reload order | Virtual clear/load, global assignment and temporary cleanup |
| loadSession | Merged traversal, existing-array selection, normalization and final flags | Null-reference rebinding, namespace array_merge, typed array writes and initialize by reference |
| save | Snapshot traversal, empty pruning, strict metadata-only comparison, writing and flags | Namespace array_keys, global writes, original error-handler diagnostics and session_write_close |
| save restoration | Nonempty guard before restoring the captured session | Scoped snapshot assignment after restore_error_handler |

Normal arrays are traversed in Rust. Later entries that are PHP references remain live, while replacing the bag property does not replace the active snapshot. Namespace functions that return objects or iterators use a scoped generator without reading unused iterator keys. Non-array session values and unusual offset types retain PHP's warnings, conversions and errors.

The save snapshot preserves nested references. Empty bags are omitted from serialization and restored in memory only when the current session is nonempty, including after a write exception. A metadata key represented by a numeric string remains distinct from an integer returned by array_keys. Flags are published only after writing and restoration complete. Scoped reference slots and sensitive native parameters keep callback captures visible to Zend without extending their lifetime through exception arguments.

The boundary file adds 36 cases and 138 assertions; the supplemental suite contains 1,363 cases and 3,645 assertions per backend. Twenty-two implementation mutations reject missing guards, altered normalization/pruning, incorrect metadata key types, skipped loading/writing, changed flags, missing sensitivity, altered cleanup and PHP routing fallbacks. All candidate mutations are restored before the full gates. Twenty-five isolated CLI scenarios compare magic/uninitialized properties, iterators, unusual offsets, malformed globals, errors, warning-handler forwarding, partial writes and temporary destruction with exception arguments visible or hidden. Six FPM exchanges use actual files and cookies to compare lazy loading, persistence, failed writes, shared references, clearing and an externally started session. The unchanged original NativeSessionStorage suite still has 22 cases and 46 assertions.

Each normal worker handles 307 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 328 scenarios. Existing tests, fixtures and expectation modules remain unchanged. Configuration is covered below. Session proxies, other storages and handlers follow; complete HttpFoundation, MVC/DI, broader platform support and measured performance remain open.

## NativeSessionStorage configuration

| Operation | Native policy | PHP/Zend boundary |
| --- | --- | --- |
| Constructor | Default option union, shutdown guard/publication and virtual setter order | Session-module guard, reference writes, shared PHP static flag and method calls |
| setOptions | Header/status guards, allowed-name list, traversal, isset selection, exact secure=auto skip and directive bytes | Namespace array_flip, unusual whitelist offsets, ini_set and scoped cleanup |
| setSaveHandler | Proxy/interface selection, wrapping/default choice, publication, guards and registration | Literal instanceof checks, object construction, typed properties, namespace session functions |
| getSaveHandler, getMetadataBag, isStarted | Direct scoped property access stays PHP | Existing visibility and return contracts |
| getId, setId, getName, setName | Direct handler forwarding stays PHP | Existing virtual calls, coercion and errors |
| setMetadataBag | Direct nullable object assignment stays PHP | Existing MetadataBag construction and scoped assignment |

Default insertion preserves input key order, explicit nulls, nested references and the caller's array. Shutdown registration is shared by NativeSessionStorage instances within a request; a failure before publication leaves it retryable. Reentrant construction preserves the original callback order and partial state.

Option handling retains namespace array_flip, including custom arrays and ArrayAccess results. Existing null whitelist entries remain absent; false and zero remain present. The native traversal observes later referenced values and whitelist mutations while keeping its original input snapshot. Directives preserve raw bytes and integer keys. Whitelist and directive arguments retain their original temporary-expression semantics when namespace overrides require references. Only the exact string pair cookie_secure=auto is skipped.

Handler selection does not wrap an existing AbstractProxy twice. The new handler is published before header/status guards, and engine registration uses the current property after callbacks. Failed registration leaves that property assigned. A private group of temporary references is detached from native exception arguments before locals are unset. This preserves the original release order while allowing by-reference INI callbacks to retain values, including references held by typed properties. Six isolated probes check scalars, objects, callback replacements and exceptions with visible or hidden arguments. Three additional implementation mutations verify escaped values, private-group cleanup and input destruction order.

Twenty-seven implementation mutations reject altered defaults, guards, publication order, filtering, wrapping, scoped cleanup, temporary argument semantics and PHP routing fallbacks. Every mutation is restored before final validation. The boundary file adds 39 cases and 94 assertions; the supplemental suite contains 1,402 cases and 3,739 assertions per backend. Thirty-one isolated CLI scenarios compare namespace return values, custom whitelist types, ArrayAccess order, destruction, exceptions and argument-visible lifetimes. Six FPM exchanges compare actual cookies/options, repeated construction, active-session guards, published-but-unregistered handlers, registration failure and file-backed recovery. The unchanged original NativeSessionStorage suite retains 22 cases and 46 assertions.

Each normal worker handles 313 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 359 scenarios. Existing tests, fixtures and expectation modules remain unchanged. Session proxies, other storages and handlers follow; complete HttpFoundation, MVC/DI, broader platform support and measured performance remain open.

## Session storage proxies

| Operation | Native policy | PHP/Zend boundary |
| --- | --- | --- |
| AbstractProxy::isActive | Exact PHP_SESSION_ACTIVE comparison | Namespace session_status and temporary release |
| AbstractProxy::setId, setName | Virtual activity guard, rejection and mutation sequencing | Original exception, scoped namespace call and parameter reference |
| SessionHandlerProxy constructor | Wrapper publication, internal/strict classification and save-handler name selection | Promoted handler, literal instanceof checks, virtual isWrapper, global ini_get and typed properties |
| create_sid | Truthiness selection and generation failure | Namespace session_create_id and original string return contract |
| validateId | Optional-interface guard and logical boolean conversion | Fresh scoped handler reads and virtual validation |
| updateTimestamp | Optional-interface selection and write fallback | Fresh scoped handler reads, virtual write and original bool return contract |
| Getters, isWrapper, isSessionHandlerInterface, open, close, read, write, destroy, gc | Direct PHP properties, predicates and forwarding | Original scope, engine calls, public signatures and sensitive parameters |

Constructor promotion still precedes native delegation. Wrapper state is published before a strict wrapper hook runs; reentrant mutations and failures leave the original partial state. Name selection reads the wrapper before the hook and does not recheck it afterwards. The engine name uses global ini_get even when a namespace override exists.

Validation performs logical conversion, including truthy arrays or objects returned through a magic handler property. Timestamp updates preserve the raw result until the PHP return contract checks it. Each expression reads the current handler independently, and fallback writes dispatch through the overridable proxy method. ID generation preserves falsey values, byte strings, string coercion and destruction before a generation error.

Callbacks keep actual setter parameters by reference. Escaped aliases, typed properties, argument-visible exceptions and temporary destructor failures retain PHP behavior. Native callback arguments are sensitive; clearing the private callback slot releases captured objects without overwriting escaped references. No hidden persistent PHP graph or new unsafe operation is added.

The boundary file adds 37 cases and 116 assertions; the supplemental suite contains 1,439 cases and 3,855 assertions per backend. The 24 original proxy tests retain 43 assertions. Eighteen isolated CLI scenarios compare typed references, visible exception arguments, namespace overrides, fresh magic reads, coercion and destructor lifetimes. Eighteen implementation mutations verify guards, selection, publication, native routing, sensitivity, reference capture and cleanup; every mutation is restored before final validation.

Six FPM exchanges compare actual files and cookies, lazy timestamp updates, fallback writes, identifier rotation with old-file deletion, active-session guards, failed updates and recovery in the same worker. The throwing test handler closes its file before raising the exception so that the following request can acquire the lock. Each normal worker handles 319 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 377 scenarios. Existing tests, fixtures and expectation modules remain unchanged. Other storages, handlers and remaining helpers follow; complete HttpFoundation, MVC/DI, broader platform support and measured performance remain open.

## Mock storage, PHP bridge and storage factories

| Class and operation | Native policy | PHP/Zend boundary |
| --- | --- | --- |
| MockArraySessionStorage start, regenerate, setId, save, getBag | Guards, ID truthiness, stamp/generation order, state publication and lazy lookup | Virtual methods, scoped property hooks, typed writes and errors |
| MockArraySessionStorage clear, loadSession | Snapshot/reference traversal, reset/reload order, initialization and final flags | Namespace array_merge, scoped coalescing offset writes, reference binding and typed initialize calls |
| MockFileSessionStorage constructor | Default path selection, directory/create/recheck guards and publication order | Namespace filesystem functions, warning suppression, typed property and parent construction |
| MockFileSessionStorage start, regenerate, setId | Load/publication order, optional destruction, parent regeneration and invalid-ID selection | Virtual start, parent calls, namespace PCRE and its existing expression |
| MockFileSessionStorage save | Start guard, snapshot pruning, strict metadata-key comparison and persistence choice | Scoped array operations, namespace array_keys, serialization/filesystem calls and finally publication |
| MockFileSessionStorage read, getFilePath | Empty-content selection, decode/load sequence and byte-based path framing | Scoped properties, error-handler restoration, unserialize with allowed_classes=true and return types |
| PhpBridgeSessionStorage constructor, start, clear | Virtual initialization order, lazy loading and bag clearing without resetting unrelated session data | Session-module guard, scoped callbacks, references and the external PHP session engine |
| NativeSessionStorageFactory, PhpBridgeSessionStorageFactory createStorage | Construction first, secure flag, nullable request, HTTPS decision and cookie option | Concrete PHP construction, promoted state, virtual Request method and setOptions |

The shared native iterator is reused without changing its previous callers. Array traversal retains a snapshot with live referenced entries; non-array merge results use scoped PHP iteration without requesting iterator keys. Loading retains the original null-coalescing offset assignment, including automatic initialization of an unset array property. Existing non-array values reach the original typed initialize call and fail there instead of being replaced.

Mock storage still does not start or configure PHP sessions. File saving prunes a local snapshot and always compares the metadata key with namespace array_keys, including when data is empty. A pruning failure leaves the stored property untouched. Once persistence starts, the original finally block publishes the local data even when serialization, writing, renaming or deletion fails. The started flag changes only after success; false filesystem return values remain ignored as before. Temporary file names keep the original random-byte and hexadecimal codecs, and aliases retained by namespace callbacks remain valid after cleanup.

The bridge clears registered bags while retaining foreign entries in the PHP session. Storage factories construct storage before consulting the secure flag or Request. A failed HTTPS callback releases the newly constructed storage at the original time, including when exception arguments are visible. Private reference groups and sensitive native arguments keep temporary graphs visible to Zend and detach them from saved exception frames before scoped locals are unset.

Direct getters/setters, promoted constructors, MockArraySessionStorage registration and metadata assignment, its random-ID codec, MockFileSessionStorage's scoped unlink/error-handler operation, and MockFileSessionStorageFactory's single construction expression remain PHP boundaries. Existing preload class discovery and every public/protected signature remain unchanged. No dependency or unsafe operation is added.

The new boundary file contains 37 cases and 106 assertions. The supplemental suite contains 1,476 cases and 3,961 assertions per backend. Forty-two isolated CLI scenarios compare namespace functions, suppressed warnings, directory races, invalid IDs, iterator behavior, reference aliases, errors, property state and destruction. Forty implementation mutations check guards, ordering, framing, pruning, routing, sensitivity and cleanup; all are restored before final validation.

Twelve FPM exchanges cover mock persistence without touching the PHP session engine, retained/deleted files on regeneration, failed serialization followed by recovery, empty-session deletion and reuse, external PHP session attachment, foreign-data retention, secure cookies and recovery after failed attachment. Each normal worker handles 331 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 419 scenarios. All existing tests, fixtures and expectation modules remain unchanged. Session handler implementations and remaining helpers follow before complete HttpFoundation validation. MVC/DI, broader platform support and measured performance remain open.

### Mock session file operations

The extension and the PHP fallback share the file read, write and rename operations. The temporary path stays live between the last two calls. PHP restores the caller’s error handler in a `finally` block, including when a read throws. Rust still chooses when to decode the file and when to persist the session.

Local medians in microseconds on macOS ARM64 with PHP 8.5.6 and CLI OPcache. Ten rounds rotated the five configurations. Each round ran 3,000 reads per file state through a bound `read()` closure and 200 full cycles with a real temporary directory. The before columns use `7b5915a32c`. Both native configurations use the same release build. All three Rust medians remain higher than pinned PHP.

| Operation | Pinned PHP | PHP before | PHP after | Rust before | Rust after |
| --- | ---: | ---: | ---: | ---: | ---: |
| Read missing file | 2.79 | 2.86 | 2.88 | 7.76 | 7.71 |
| Read stored data | 16.63 | 16.82 | 16.96 | 23.55 | 23.74 |
| Start, update one attribute and save | 222.52 | 226.30 | 223.81 | 236.78 | 234.90 |

## Common session handler policies

| Class and operation | Native policy | PHP/Zend boundary |
| --- | --- | --- |
| AbstractSessionHandler open, create_sid | Name publication, limiter guards and generated-ID truthiness | Namespace headers/session calls, global INI reads, arithmetic/formatting and string return contract |
| validateId, read | Prefetch publication, strict empty-data validation, cache reuse/consumption, deferred-error selection and new-ID state | Scoped typed reads/writes, Throwable catch/throw, virtual read hooks and local lifetimes |
| write, updateTimestamp | Lazy empty-encoding initialization, strict empty-data selection, destruction and new-ID reset | Null-coalescing property read, optional igbinary codec, scoped writes and virtual methods |
| destroy | Read ownership, header/cookie guards, invalidation and new-session deletion skip | SessionUtils cookie operation, scoped globals/properties, cookie parameters, unset and engine calls |
| StrictSessionHandler constructor, destroy, clear | Duplicate-interface rejection, exactly-once deletion and clearability guard | Promoted handler, parent and virtual calls, direct flag assignment/forwarding and original exceptions |
| MigratingSessionHandler constructor, close, destroy, gc, open, write, updateTimestamp, clear | Optional strict wrapping, publication order, ordered dual calls, current-result selection and optional new-storage clearing | Scoped object construction/properties, direct reads/validation, actual parameters and return contracts |
| MarshallingSessionHandler read, write, clear, create_sid | Failed-read bypass, empty-data bypass, codec sequencing, isset failure check and clearing/ID policy | PHP marshaller interface, DomainException catch, by-reference failed output, array offsets and direct forwarding |
| IdentityMarshaller marshall | String-only traversal with original keys/references | Scoped input/result, unchanged failed output and original error |

Failed prefetches remain valid identifiers so that PHP does not replace the session ID and orphan its cookie. The next matching read receives the original exception object after the prefetch fields are cleared. An empty prefetch can be reused for another ID; a nonempty or false prefetch cannot. Local exceptions survive until the original method exit even when a mismatched prefetch falls through to another read.

Empty writes destroy a session; nonempty timestamp updates retain the default success result. The optional empty igbinary encoding is initialized once. Its coalescing read remains in class scope, preserving magic access, unset typed properties, errors and temporary destruction even when the incoming data is empty. Cookie invalidation belongs only to the handler that read that ID. A strict wrapper still calls its inner deletion exactly once when the abstract handler skips a new empty session.

Migration preserves the current handler's result and invokes the new handler even after a false result. An exception stops the original sequence and remains observable, including an exception from the new handler after the current write has succeeded. Marshalling keeps empty data unchanged and treats only DomainException from decoding as an absent session. A false failed entry is present; a null entry is absent. PHP codecs, including IdentityMarshaller's unchanged unmarshall operation, remain PHP boundaries.

Serialization rejection, direct getters/predicates/forwarding, StrictSessionHandler's direct flag write, and NullSessionHandler's constants/no-op methods remain PHP. NativeFileSessionHandler, SessionHandlerFactory and database-specific handler policies are not part of this slice. No public/protected API, dependency or unsafe operation is added.

The boundary file adds 47 cases and 245 assertions; the supplemental suite contains 1,523 cases and 4,206 assertions per backend. Thirty-three isolated CLI scenarios compare namespace overrides, cached encodings, magic access, return coercion, deferred exceptions, escaped typed references and object destruction with visible or hidden exception arguments. Sensitive native slots are emptied before scoped locals are unset. Forty-five implementation mutations verify guards, order, cache consumption, native routing, sensitivity and reference cleanup; each mutation is restored before final validation.

Seven repeated FPM requests combine migration with PHP marshalling and real session files. They check read prefetch, lazy writes, ID regeneration with old-file deletion, a partially completed dual write, recovery, clearing, cookie invalidation and fresh creation in the same worker. Each normal worker handles 338 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 452 scenarios. Existing tests, fixtures and expectation modules remain unchanged. Complete HttpFoundation, MVC/DI, broader platform support and measured performance remain open.

## Native file sessions and handler factory

| Class and operation | Native policy | PHP/Zend boundary |
| --- | --- | --- |
| NativeFileSessionHandler constructor | Byte separator count and suffix, directory guards, INI identity and write selection | Namespace filesystem/INI calls, original diagnostics, scoped parameters and temporary lifetimes |
| NativeFileSessionHandler clear | Path selection, recursive iterator traversal and exact session-file prefix | SPL iterators, actual file paths, namespace unlink and failure propagation |
| SessionHandlerFactory createHandler | Ordered connection/DSN selection, query-option union, closure TTL precedence, optional dependency guards and construction sequence | URL/query codecs, PHP handler constructors, external Cache/Doctrine APIs and scoped references |
| Cache handler options | Ordered prefix/TTL intersection with original reference cells | Namespace override and constructor argument expression semantics |

Byte operations preserve non-UTF-8 input. Each original unqualified function call retains its own lazy resolution state, so functions introduced after a warm call affect only unresolved call sites. Query values take precedence over explicit options, except for an explicit Closure TTL; existing connection objects still ignore options. File DSNs retain their full path text, and OCI conversion still falls through to PDO construction after obtaining the native connection.

PHP owns filesystem operations, the session engine, codecs, actual constructors and external Cache/Doctrine calls. Native traversal retains SPL order, fixed case-sensitive session-file names and getRealPath behavior for symlinks. Directory creation rechecks a failed mkdir before raising the original error. Sensitive private slot groups are cleared before scoped references are unset, preserving escaped aliases and exception arguments. No Symfony public/protected API, dependency or unsafe operation is added.

The boundary file adds 34 cases and 173 assertions; the supplemental suite contains 1,557 cases and 4,379 assertions per backend. Forty-six isolated CLI scenarios compare raw bytes, namespace overrides, late function resolution, query precedence, escaped references, partial failure and destruction. Twenty-seven implementation mutations verify routing, guards, byte operations, option references, native filtering, sensitivity and cleanup; each mutation is restored before final validation.

Fifteen FPM exchanges use actual file and SQLite handlers selected by the factory. They compare persisted data, warm reads, regeneration with deletion, failed directory creation and recovery, recursive clearing, strict-mode replacement, SQL-row deletion and cookie headers in the same worker. Each normal worker handles 353 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 498 scenarios. Existing tests, fixtures and expectation modules remain unchanged. Database-specific handlers and remaining helpers follow; complete HttpFoundation, MVC/DI, broader platform support and measured performance remain open.

## Redis session handler policy

| Operation | Native policy | PHP/Zend boundary |
| --- | --- | --- |
| Construction | Option-key traversal, whitelist, original difference indices and rejection order | Per-call-site namespace resolution, promoted client, typed property assignment and original formatting |
| doRead, doWrite | Error-reply detection, falsey data selection, TTL source selection and boolean success | Client calls, scoped property reads, key expression evaluation, integer conversion and return contracts |
| doDestroy | Shared unlink cache, strict-false result, fallback selection and ordered calls | PHP static variable, scoped assignment, Throwable catch and client protocol |
| updateTimestamp | Empty-data/encoded-empty selection, virtual destruction and TTL fallback | Optional igbinary codec, Closure execution, current property reads and expire return coercion |
| clear | Client-family selection, shard traversal, repeated scans, cursor truthiness and nonempty deletion | PHP destructuring, referenced scan cursors, argument unpacking, external clients and iterable diagnostics |
| shutdown | Reset-interface guard | Actual reset call and external connection ownership |

An unlink result of zero or null does not disable unlink; strict false or a caught Throwable does. The original function-static cache is shared across instances and reset by PHP between requests. A reentrant unlink call can change that cache before the outer result is assigned. Empty scan batches continue when the cursor remains truthy, and each next call reads the current client and prefix. Predis receives a key array; the extension clients receive unpacked keys. RedisArray uses the selected host instance, and RedisCluster receives the current master.

PHP owns external Redis/Predis/Relay clients, protocol operations, actual parameters, scoped typed properties, casts, codecs, destructuring, catch boundaries and cleanup. Rust retains no hidden persistent PHP object graph. Constructor cleanup preserves the promoted client's local lifetime when a namespace hook replaces the property and then throws. Escaped options and scan-cursor references retain their final values. Close/gc constants remain PHP. No Symfony public/protected API, production dependency or unsafe operation is added.

The boundary file adds 32 cases and 127 assertions; the supplemental suite contains 1,589 cases and 4,506 assertions per backend. Thirty-six isolated CLI scenarios cover all four scan paths, raw bytes, namespace caches, error replies, reentrant deletion, return coercion, generator cleanup, escaped aliases and exception frames. They run with a private no-INI PHP invocation so controlled client doubles do not conflict with installed Redis/Relay extensions. Thirty-three restored implementation mutations verify guards, ordering, native routing, strict comparisons, cursor ownership and private cleanup.

Nine repeated FPM requests use a real private Redis server and the actual Predis client. They compare persisted bytes, refreshed TTLs, regeneration with old-key deletion, a controlled unlink failure and real DEL fallback, refused writes and recovery, prefix clearing, foreign-key retention, strict identifier replacement and cookie headers. Session keys share a cluster hash tag so the private cluster fixture can delete a batch atomically. The lifecycle runner requires redis-server and redis-cli and reuses the existing isolated Redis service. Each normal worker handles 362 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 534 scenarios. All existing tests, fixtures and expectation modules remain unchanged. Memcached follows below; PDO, MongoDB and remaining helpers follow; complete HttpFoundation, MVC/DI, broader platform support and measured performance remain open.

## Memcached session handler policy

`src/http_foundation/session/storage/memcached.rs` implements option validation, read/delete status policy, empty timestamp selection and expiration arithmetic through five sensitive native helpers.

| Operation | Native responsibility | Retained PHP boundary |
| --- | --- | --- |
| Constructor | Supported-key traversal, null-aware expiretime/ttl precedence and publication order | Call-site namespace caches, scoped typed assignments, original error formatting and promoted-client lifetime |
| Read | Strict false detection, strict missing-status comparison and falsey empty-data selection | Actual client/key expression, return coercion and scoped cleanup |
| Compatible TTL | Closure/null selection, exclusive 30-day threshold, checked integer addition and 2038 ceiling | Closure execution, current INI value, clock, mixed PHP operators, namespace min and typed return |
| Timestamp and delete | Empty/igbinary selection, touch sequencing, truthy deletion short circuit and loose missing-status comparison | Virtual destroy, optional codec, actual client calls and mixed comparison |

Expiretime remains the first non-null option, including zero. The constructor writes TTL before prefix, so a failed prefix conversion retains the earlier assignment. A TTL of exactly 2,592,000 stays relative; larger values become absolute and are capped at 2,147,483,647 without a lower clamp. The Number enum promotes integer overflow to floating point and preserves PHP's treatment of NaN and infinity. Mixed values still use PHP's operators and diagnostics. Namespace function resolution keeps its warmed call-site behavior, including the original expression for by-reference namespace min calls.

A false read is missing only when its result code is strictly equal to RES_NOTFOUND. Deletion retains the original loose comparison after a falsey result. Timestamp updates ignore a false touch result. Close, the direct write/getter methods and constant gc remain PHP; the write method calls the native TTL policy. The external Memcached extension and its protocol implementation remain dependencies. Private reference groups keep PHP values visible to Zend, preserve escaped aliases and release the promoted constructor parameter in its original order. No Symfony public/protected API, production dependency or unsafe operation is added.

The new boundary file adds 32 cases and 103 assertions; the supplemental suite contains 1,621 cases and 4,609 assertions per backend. Thirty-two isolated CLI scenarios compare namespace overrides and warm caches, numeric strings, overflow, NaN, infinity, clock failures, strict/loose status codes, raw bytes, by-reference errors, return coercion, sensitive arguments, escaped options and destructor lifetimes. Twenty-nine restored implementation mutations verify option checks, precedence, arithmetic, read/delete policy, native routing, aliases and cleanup. The controlled CLI client runs without php.ini so an installed extension cannot replace the double.

Ten FPM exchanges use the real Memcached extension and a private loopback server. They compare persisted bytes, relative and absolute expiration, refresh after a shortened TTL, regeneration with old-key deletion, write failure and recovery, expired-ID replacement, empty-session suppression, foreign-key retention and exact cookie headers. The original 17 Memcached cases now pass locally with 44 assertions; no upstream test or skip ledger is changed. The full component has 2,423 cases, 4,626 assertions and 26 inventoried optional skips in each backend.

The lifecycle runner requires a memcached executable and loaded PHP extension. `--memcached-server` selects a private binary; `--memcached-extension` loads a separate module without editing global configuration. The HttpFoundation runner accepts the same module option and requires Memcached coverage. CI installs the daemon alongside its existing PHP extension. Local validation uses Memcached 1.6.47, libmemcached 1.2.0 and PHP memcached 3.4.0 built in a private temporary directory. Each normal worker handles 372 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 566 scenarios. Normal and authoritative autoload modes pass the same checks. Every existing test, fixture and expectation module remains unchanged. PDO, MongoDB and remaining helpers follow; complete HttpFoundation, MVC/DI, broader platform support and measured performance remain open.

## PDO configuration and connection policy

`src/http_foundation/session/storage/pdo_connection.rs` implements constructor selection, option traversal, URL-to-DSN policy and lazy connection guards through four sensitive native helpers.

| Operation | Native responsibility | Retained PHP boundary |
| --- | --- | --- |
| Constructor | Strict error-mode guard, PDO/URL/DSN selection, null-aware option traversal and ordered publication | PDO attributes, typed private properties, defaults, original exception and current namespace contains call |
| URL conversion | Alias selection, prefix removal, driver enum, socket/network precedence, byte framing and per-call-site caches | PCRE rewrite, URL/query decoding, mixed keys/comparisons, ArrayAccess, namespace functions and return coercion |
| Open | Expired-state reset, connection presence and parent-open sequencing | Actual PDO construction, DSN argument expression, INI/session engine and parent method |
| Connection getter | Lazy versus existing connection selection and return sequencing | Scoped isset/magic hooks, current DSN/INI fallback, PDO constructor/attributes and return type |

A supplied PDO must use exactly ERRMODE_EXCEPTION before it is published. A failed driver read leaves that PDO assigned and skips later options. Explicit options override decoded credentials; null options retain existing defaults except TTL, which resets to null. Unknown options remain ignored. Private PHP callbacks preserve typed assignments, inherited hooks, partial writes and original errors.

Driver aliases are applied before removing the pdo_ or pdo- prefix. PHP's URL parser still rejects underscore schemes; the native path does not broaden accepted input. A parse_url result of false returns the current original DSN. MySQL socket queries skip host/port framing, and string zero remains a nonempty charset, socket, host or port. Rust builds byte strings without UTF-8 normalization. Each original substr call site keeps an independent namespace cache. Mixed values and ArrayAccess remain explicit PHP boundaries, including illegal array-key errors, indirect-reference notices and destructor timing. Escaped input, path and driver aliases survive cleanup, and private groups detach captured graphs from exception frames.

The new boundary file adds 40 cases and 111 assertions; the supplemental suite contains 1,661 cases and 4,720 assertions per backend. Twenty-three isolated CLI scenarios compare namespace replacement and warm caches, mixed driver values, ArrayAccess, byte strings, query arrays, missing paths, by-reference callbacks, exact errors, sensitive arguments, escaped aliases and object lifetime. Thirty-two restored implementation mutations verify mode checks, options, aliases, framing, short circuits, independent caches, lazy connection guards, native routing and cleanup. All existing tests, fixtures and expectation modules remain unchanged.

Eleven FPM exchanges use actual SQLite sessions and a configurable table. They compare URL-based, save-path and supplied-PDO connections, lazy identity reuse, connection and URL errors, recovery, persisted values, regeneration, deletion and exact cookie headers. Supplied PDO instances stay connected after close; lazy connections close and reconnect as before. Each normal worker handles 383 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 589 scenarios. Normal and authoritative Composer loading run the same checks.

PDO itself, connection execution and its attributes remain engine boundaries. Doctrine DBAL stays PHP. Transaction and close policy are covered below; schema construction, read/write SQL policy and lock acquisition follow before MongoDB and the remaining HttpFoundation helpers. Actual database integration here uses SQLite; DSN framing tests do not establish remote MySQL, PostgreSQL, Oracle or SQL Server support. No Symfony public/protected API, production dependency or unsafe operation is added. Complete HttpFoundation, MVC/DI, broader platform support and measured performance remain open.

#### PDO constructor defaults

Rust selects the options in declaration order. The PHP callback for a missing option reads and writes the same named property, preserving the typed assignment even after the property has been unset. A null or absent TTL clears it. We compared 1,114 construction and reinitialization cases against `b13f2712da` with PHP alone and with both the current and previous extension builds.

The following medians measure only `new PdoSessionHandler(null, $options)` and destruction, without opening a database connection. Each of 12 rounds rotated process order and timed 15,000 constructions per case on macOS ARM64 with PHP 8.5.6, CLI OPcache and the same release extension in both native runs. The native constructor is still 11.7 to 14.3 times as expensive as pinned PHP in these cases. The change in median time relative to the previous native version is under 1% in either direction.

| Options | Pinned PHP (ns) | Extension at `b13f2712da` (ns) | Extension with named defaults (ns) |
| --- | ---: | ---: | ---: |
| No options | 217.8 | 2,657.9 | 2,636.6 |
| Only `db_id_col` | 216.3 | 2,664.2 | 2,648.4 |
| All ten options | 212.8 | 3,029.5 | 3,043.7 |
| Ten null options | 228.2 | 2,702.9 | 2,676.3 |

## PDO transaction and close policy

`src/http_foundation/session/storage/pdo_transaction.rs` implements transaction guards and closing policy through five sensitive native helpers.

| Operation | Native work | PHP boundary |
| --- | --- | --- |
| Begin | Active guard, strict driver selection, SQLite reservation and MySQL isolation sequence, active publication | Actual PDO calls and scoped property reads/writes |
| Commit | Active guard, driver selection and successful-state reset | PDO operations and the original PDOException-only catch and rollback scope |
| Rollback | Active guard, driver selection and successful-state reset | PDO operations and scoped property writes |
| Close | Commit first, live unlock traversal, deferred-GC ordering, strict-false DSN selection and disconnection | Namespace array_shift/time, SQL interpolation, PDO preparation/binding/execution and scoped cleanup |

SQLite still uses BEGIN IMMEDIATE TRANSACTION, COMMIT and ROLLBACK through exec; other drivers use the PDO transaction methods, with MySQL isolation set first. State is published only after the operation returns, and a false result remains ignored as in PHP. Only PDOException triggers commit rollback. The active guard stays outside that catch, and a rollback exception supersedes the commit exception without an added previous exception.

Close drains the current queue, including additions from callbacks and destructors. A falsey shifted entry stops traversal. Deferred GC resets its flag before preparing the deletion statement. An unlock or GC failure retains the original partial state and skips disconnection. Supplied PDO objects remain connected; every DSN value except strict false selects lazy disconnection, including null and string zero. Private reference groups are cleared before unsetting actual locals, preserving escaped aliases and destruction even when exception arguments are retained.

The slice adds 24 boundary cases and 110 assertions, 15 isolated CLI scenarios and nine FPM exchanges per backend and autoload mode. The supplemental suite contains 1,685 cases and 4,830 assertions. Twenty-eight restored implementation mutations verify guards, driver selection, operation/publication order, exception selection, traversal, GC, strict-false disconnection, native routing, sensitivity and private cleanup. Every existing test, fixture and expectation module remains unchanged.

Real SQLite/FPM checks cover commits, rollback after injected commit failure, rollback after a missing-table read, deferred collection, deletion/cookies and recovery in one worker. Each normal worker handles 392 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 604 scenarios. Normal and authoritative Composer loading run the same checks. Schema construction, read/write SQL policy and advisory lock acquisition remain for later slices. Doctrine, Twig and database clients remain PHP. Actual remote database platform support, complete HttpFoundation, MVC/DI and performance measurements remain open.

## PDO schema and DDL policy

`src/http_foundation/session/storage/pdo_schema.rs` implements schema selection, column traversal and CREATE TABLE/INDEX framing through five sensitive native helpers. Rust driver and column enums keep Doctrine types distinct from direct SQL types, including SQL Server's unsigned Doctrine bigint options and its plain BIGINT DDL.

| Operation | Native work | PHP boundary |
| --- | --- | --- |
| Configure schema | Existing-table and same-database guards, editor/legacy selection and return sequencing | Doctrine methods, method_exists namespace hook, bound PDO exec callable and scoped arguments |
| Modern table builder | Driver selection, ordered column/type traversal and MySQL option selection | Actual Doctrine column/table/index editors, original construction chains and scoped field reads |
| Legacy table mutation | Driver selection, ordered columns/options, primary-key and index sequence | Actual Doctrine methods, original argument expressions and partial mutations |
| Create table/index | Lazy connection sequence, strict driver selection, byte framing and repeated field reads | PDO calls, property interpolation, original PDOException-only catch and rollback scope |

The five driver mappings preserve binary IDs, ID length 128, nullability, lifetime/time widths, unsigned metadata, InnoDB and the expiry index. Builder initialization still precedes driver selection; schema edit still runs before building the table. The legacy path mutates the supplied schema, while the modern path returns the editor's created schema. Existing tables skip the database callback and connection entirely.

SQL framing accepts the same byte strings without quoting or normalization. Index fields are read again in their original order, and PDO's method receiver is captured before evaluating the index argument. An error while framing the table remains outside the execution catch; an index-field or execution PDOException invokes rollback. Connection overrides, false exec results, namespace caches, escaped schema aliases, partial DDL effects and exception-owned objects retain PHP behavior.

The slice adds 34 boundary cases and 192 assertions, 15 isolated CLI scenarios and eight FPM exchanges per backend and autoload mode. The supplemental suite contains 1,719 cases and 5,022 assertions. Thirty-two restored implementation mutations verify driver/column mappings, guards, order, SQL fragments, error scope, native routing, aliases, sensitivity and private cleanup. The isolated test runtime now declares doctrine/dbal ^4.3, locked to 4.6.0 with doctrine/deprecations 1.2.0; every previously locked package remains unchanged. This is a test dependency, with no production dependency change.

Real SQLite/FPM checks run Doctrine's modern and legacy APIs and direct PDO creation, then compare actual columns, indexes and persisted session bytes. Existing/different schemas, duplicate tables, a table left after index failure and subsequent recovery are covered. Each normal worker handles 400 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 619 scenarios. Normal and authoritative Composer loading run the same checks. Every existing test, fixture and expectation module remains unchanged. PDO read/write SQL policy and advisory lock acquisition remain next, followed by MongoDB and other HttpFoundation helpers. Doctrine, Twig and database clients remain PHP; complete HttpFoundation, MVC/DI, remote database validation and performance measurements remain open.

## PDO lock acquisition and SELECT policy

`src/http_foundation/session/storage/pdo_lock.rs` implements locking SELECT construction, advisory acquisition plans and integer key conversion through three sensitive native helpers. The driver enum and key plans keep SQL selection and operation order in Rust, without adding persistent ownership of PHP objects.

| Operation | Native work | PHP boundary |
| --- | --- | --- |
| SELECT | Strict transaction mode, begin-before-driver sequencing, byte framing, FOR UPDATE and SQL Server hints | Transaction helper, scoped field reads and original error construction |
| MySQL advisory lock | First 64 bytes when the built-in function applies, SQL and binding plan, acquire-before-release sequence | Namespace substr hook, PDO prepare/bind/execute and scoped locals |
| PostgreSQL advisory lock | Signed little-endian integer conversion and architecture-specific binding plan | PDO calls, second-word namespace slicing on 32-bit PHP and short-key diagnostics |
| Unsupported locks | Driver classification and failure selection | Existing SQLite and unsupported-driver DomainExceptions |

Nontransactional SELECT paths never read the driver. Transactional paths start the transaction before selecting SQL, so a connection callback can change the driver. MySQL, PostgreSQL and Oracle use FOR UPDATE; SQL Server uses UPDLOCK/ROWLOCK; SQLite relies on BEGIN IMMEDIATE. Column names retain raw bytes and their original read order.

Advisory lock acquisition prepares and binds the release statement without executing it. Existing close policy drains the queued releases. False PDO execution or binding results remain ignored as before. MySQL still uses a 50-second timeout. Namespace function caches, by-reference identifier replacement, client replacement during prepare, partial failures and statement destruction retain their PHP behavior. Complete PostgreSQL keys use native signed conversion; short strings keep the original PHP indexing and ord calls so warning order, deprecations and throwing handlers remain compatible.

The slice adds 44 boundary cases and 219 assertions, 21 isolated CLI scenarios and nine FPM exchanges per backend and autoload mode. The supplemental suite contains 1,763 cases and 5,241 assertions. Thirty-one restored implementation mutations verify lock modes, begin/driver order, SQL fragments, key conversion, binding order/types, namespace caches, errors, routing, sensitivity, aliases and cleanup. All existing tests, fixtures and expectation modules remain unchanged.

Real SQLite/FPM checks exercise competing connections, persistence, no-lock reads, expired and missing rows, unsupported advisory locks and recovery. Each normal worker handles 409 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 640 scenarios. Normal and authoritative Composer loading run the same checks. Remote MySQL/PostgreSQL advisory behavior and a 32-bit PHP runtime are not certified by these local tests. PDO read/write loops, mutation SQL and collision retries remain next, followed by MongoDB and remaining helpers. Complete HttpFoundation, MVC/DI and performance measurements remain open.

## PDO statement preparation policy

`src/http_foundation/session/storage/pdo_statement.rs` implements INSERT, UPDATE and MERGE preparation through three sensitive native helpers. Rust driver/statement enums, typed literal/field parts and fixed binding plans own SQL construction and sequencing. PHP retains the PDO client and PHP stream resources.

| Operation | Native work | PHP boundary |
| --- | --- | --- |
| INSERT/UPDATE | Driver choice, stream/raw selection, SQL bytes and named binding order | Scoped data assignments, stream calls, PDO prepare/bind and original expiry expressions |
| MERGE selection | Fresh driver checks, version-gate policy and unsupported return | PDO server-version attribute and the two independent namespace version_compare sites |
| MERGE SQL | MySQL duplicate-key, SQLite replace, PostgreSQL conflict and SQL Server HOLDLOCK framing | Scoped column reads, without escaping or normalization |
| MERGE bindings | Driver reread after prepare, stream creation sequence and named/positional plan | Actual bindParam references, repeated expiry/time expressions and scoped cleanup |

Oracle still uses EMPTY_BLOB with RETURNING, and Oracle/SQL Server INSERT and UPDATE paths prepare a rewound memory stream before reading SQL fields. MERGE checks MySQL, SQL Server 10+, SQLite and PostgreSQL 9.5+ in the original order. Driver reads are fresh after version callbacks, and the binding driver is read again after prepare. A custom PDO or namespace callback can therefore change later selection without changing SQL already built.

SQL fields keep their raw bytes and repeated read order. The two SQL Server ID bindings share the same reference; its two LOB bindings share the same stream variable. Prepared statements retain their bound values after the helper and handler are gone. Actual PDO receivers, namespace codecs, clock/expiry expressions, ignored false returns, partial bindings and exception lifetimes remain PHP boundaries. Cleanup unsets the original bindings instead of assigning null to references retained by PDO or namespace callbacks.

The slice adds 31 boundary cases and 381 assertions, 22 isolated CLI scenarios and nine FPM exchanges per backend and autoload mode. The supplemental suite contains 1,794 cases and 5,622 assertions. Thirty-four restored implementation mutations verify stream selection/order, Oracle/SQL Server details, upsert framing, binding plans, version gates, driver rereads, aliases, cleanup, sensitivity and native routing. All existing tests, fixtures and expectation modules remain unchanged.

Real SQLite/FPM checks execute retained statements after handler destruction, then compare binary persistence, expiry, duplicate/missing-table errors and recovery. Each normal worker handles 418 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 662 scenarios. Normal and authoritative Composer loading run the same checks. Remote database execution remains unvalidated by these local tests. PDO read/write loops, collision retries and remaining mutation policy follow, then MongoDB and other HttpFoundation helpers. Complete HttpFoundation, MVC/DI and performance measurements remain open.

## PDO read/write and collision policy

`src/http_foundation/session/storage/pdo_io.rs` implements TTL selection, read/write decisions and SQLSTATE collision recovery through four sensitive native helpers. The existing public/protected PHP signatures and original fallback implementation remain unchanged.

| Operation | Native work | PHP boundary |
| --- | --- | --- |
| TTL | Closure/value selection and null-only INI fallback | Scoped property reads, closure invocation, INI access and integer cast |
| Write | MERGE or UPDATE/INSERT selection, row-count guard and retry sequencing | Actual PDO statements, original PDOException catches and rollback |
| Read | Advisory guard, SELECT loop, expiry comparison, stream selection and empty-row insertion guards | Scoped rows/references, casts, PDO, clock/filter/stream hooks and typed return |
| Collision | SQLSTATE class 23 matching, write retry or rollback/begin/reselect | Original exception object, mixed string coercion, namespace hook and catch scope |

TTL evaluation remains outside the write PDOException catch. SQL failures trigger the original rollback; TTL failures and non-PDO errors retain their prior transaction state. Reads restart the transaction after a duplicate insert. A subsequent empty SELECT fails only when an insert statement was assigned, so a failed prepare can still be retried. Strict sessions, nontransactional reads and SQLite skip empty-row insertion. Advisory releases remain queued until close.

Expiry is strict: a row expiring at the current second is still readable. Resource detection precedes a fresh data lookup, preserving ArrayAccess side effects and stream aliases. Mixed clocks, namespace functions, PHP return coercion and temporary destruction retain their original semantics. Read and write SQLSTATE prefix sites cache independently, including mixed codes after late namespace registration. Private callback/state groups are cleared before local bindings are unset, so live exceptions do not retain the handler or erase escaped references.

The slice adds 34 boundary cases and 182 assertions, 22 isolated CLI scenarios and 11 FPM exchanges per backend and autoload mode. The supplemental suite contains 1,828 cases and 5,804 assertions. Thirty-one restored implementation mutations verify TTL fallback, collision class/sequencing, write selection, read binding, expiry/resource rules, empty-row guards, namespace cache behavior, exception scope, sensitivity and cleanup. All existing tests, fixtures and expectation modules remain unchanged.

Real SQLite/FPM checks compare binary read/write persistence, expiration, TTL and SQL failures, rollback state, closed transactions and subsequent recovery. Each normal worker handles 429 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 684 scenarios. Normal and authoritative Composer loading run the same checks. Remote database concurrency, complete HttpFoundation, MVC/DI and performance measurements remain open. PDO deletion/timestamp/clear policy follows, then MongoDB and remaining helpers.

## PDO deletion, timestamp and collection policy

`src/http_foundation/session/storage/pdo_mutation.rs` completes PDO mutation decisions and SQL framing through four sensitive native helpers. Rust uses a mutation enum and literal/field parts for DELETE by ID, timestamp UPDATE, full clearing and deferred collection. Binding loops keep the original argument order and ignored false PDO results.

| Operation | Native work | PHP boundary |
| --- | --- | --- |
| Destroy | DELETE bytes and prepare/bind/execute sequencing | Scoped identifier reference, actual PDO calls and PDOException rollback |
| Timestamp | Strict empty/codec guard, virtual deletion selection and ordered value bindings | Codec/clock hooks, casts, original catch scopes and public destroy override |
| Expiry | Standard-clock capture before TTL, checked PHP-width addition and float overflow | TTL selection helper, scoped operands and complete custom-clock expression |
| Clear | DELETE bytes | Virtual getConnection receiver evaluated before SQL fields, actual exec and failure propagation |
| Deferred collection | DELETE bytes with strict expiry comparison | Existing close/GC sequencing, flag reset, clock binding and external PDO |

Destroy SQL construction remains outside its PDOException catch. Timestamp SQL preparation remains inside its catch; TTL, clock and codec errors before that preparation retain their original scope. Clear still propagates errors without rolling back. False PDO results do not change the original success result. Parent deletion guards and cookie behavior remain intact, including expired empty sessions that must not be revived.

The standard clock is captured before a slow TTL callback. Integer overflow becomes a PHP float rather than wrapping or saturating. A namespaced clock keeps the complete PHP addition expression because a reference returned by time() may be changed by the TTL callback before addition. Clock resolution is cached at the original call site; late hooks do not replace an already resolved global clock. Native cleanup preserves bound identifiers, receiver selection, temporary destruction and live-exception lifetimes.

The slice adds 41 boundary cases and 196 assertions, 31 isolated CLI scenarios and 13 FPM exchanges per backend and autoload mode. The supplemental suite contains 1,869 cases and 6,000 assertions. Thirty-seven restored implementation mutations verify SQL predicates/columns, binding order, false results, empty/codec guards, expiry/overflow, clock references/caches, receiver selection, catch scope, cleanup, sensitivity and native routing. All existing tests, fixtures and expectation modules remain unchanged.

Real SQLite/FPM checks cover lazy timestamp persistence without data replacement, expired empty sessions, missing rows, deletion, full clearing, deferred collection, exact deletion cookies, rollback scopes and recovery. Each normal worker handles 442 requests per backend and autoload mode, plus the separate four-request fallback pool; isolated CLI coverage contains 715 scenarios. Normal and authoritative Composer loading run the same checks. Direct forwarding, the read wrapper catch, the expiration getter and GC flag assignment remain explicit PHP boundaries. Remote database concurrency, complete HttpFoundation, MVC/DI and performance measurements remain open. MongoDB and remaining HttpFoundation helpers follow.

## MongoDB environment before the native handler

The local component gate now loads the actual MongoDB PHP driver and runs a private MongoDB server, matching the existing CI service coverage. The 14 original MongoDbSessionHandler cases pass with 31 assertions instead of being skipped. With the local optional extensions, the complete unchanged suite has 2,425 cases, 4,657 assertions and 14 exact optional skips per backend. The existing skip ledger and every committed test, fixture and expectation module remain unchanged.

`--mongodb-extension` supplies a module through the temporary common INI inherited by both backends and their PHP subprocesses. `--mongodb-server` selects a private loopback daemon with an isolated port and data directory; it overrides an inherited URI and is stopped in a finally block. Without that option, an explicit `MONGODB_URI` selects a dedicated existing test service and the runner leaves its lifecycle to the caller. A real driver ping precedes all component tests. Missing dependencies or readiness failures abort the gate.

Ten additional Python guards and ten restored mutations cover the extension requirement, endpoint choice, startup retries, failed startup, timeouts and cleanup. Real PHP/process probes verify refusal before PHPUnit and both ownership modes. Local tools are MongoDB Community 8.0.40 and PHP mongodb 2.5.10, installed only in a temporary development directory. The server's official archive checksum is verified. This test infrastructure supports the native handler below; the external driver remains a dependency.


## MongoDB session handler policy

Seven native helpers now implement MongoDbSessionHandler policy:

| Helper | Native responsibility | PHP/Zend boundary |
| --- | --- | --- |
| `symfony_rust_mongodb_construct` | Required options, client selection, default fields and publication order | Client resolution, scoped property assignment, namespace coercion and Zend array merging |
| `symfony_rust_mongodb_clock` | Checked addition/multiplication in PHP integer width, float promotion on overflow, original call-site selection | Global clock, complete custom-clock expression and BSON constructor |
| `symfony_rust_mongodb_ttl` | Closure/current-value selection and null-only INI fallback | Callback invocation, property reads and INI access |
| `symfony_rust_mongodb_timestamp` | Strict empty/codec guard and virtual destroy/update selection | Codec, scoped arguments, destruction and return coercion |
| `symfony_rust_mongodb_document` | Typed filter/field/projection/update/delete plans, operators, flags and ordered assembly | Individual PHP array entries preserve key conversion and expression evaluation |
| `symfony_rust_mongodb_execute` | Write, timestamp, destroy, clear and collection sequences; null collection result | Actual driver calls, BSON construction and scoped locals |
| `symfony_rust_mongodb_read` | First-document traversal and missing-session result | Zend cursor protocol and the original scoped property/string expression |

Document and Operation enums make the supported plans explicit. Read filtering keeps `>=` expiration and a single-result projection; collection keeps strict `<` expiration and ignores the supplied maxlifetime as before. Writes upsert binary data, timestamp updates neither upsert nor replace it, deletion targets one document and clearing targets the whole collection. Duplicate field names retain last-assignment behavior and numeric keys retain PHP's conversion. A cursor is not advanced after its first document.

Zend's array merge also unwraps references with no remaining external alias in the source array. A native shallow copy initially retained these containers; an isolated regression probe caught the difference in both source and stored options. The implementation therefore keeps this engine operation while Rust selects defaults and initialization order. Custom namespace merge functions retain their original literal arguments, including by-reference errors, and late function replacement keeps the original resolution cache. Checked integer arithmetic preserves addition overflow separately from multiplication overflow; the actual BSON constructor still rejects unsupported float values. Original exception scopes, temporary destruction, escaped aliases and sensitive native argument groups remain intact.

New checks include 25 boundary cases with 88 assertions and 33 isolated process cases with 297 assertions. They compare the real PHP implementation with native execution and require the expected native frames. Minimal external-driver doubles make the isolated call/lifetime observations deterministic; the unchanged 14 MongoDB cases and real FPM checks exercise the actual driver and database. All previously committed tests, fixtures and expectation modules remain unchanged.

Thirty-seven restored implementation mutations verify required options, defaults, publication order, checked arithmetic, null-only TTL fallback, codec identity/lifetime, query and update documents, cursor early return, namespace caches, sensitivity and all native entry routes. The restored implementation passes both new suites.

Seventeen FPM requests compare actual find/update/delete commands, persisted bytes, expiry, lazy timestamps, missing rows, empty-session behavior, single deletion, clearing, garbage collection, errors, cookies and subsequent recovery. Four of these requests use PHP's session engine to verify serialization and lazy writes. Unique per-run databases prevent interference when the CI service is reused and are removed in a finally block. The unchanged PHP Client API, MongoDB driver and server remain dependencies; close remains a constant PHP boundary. No Symfony public/protected API, production dependency or unsafe operation is added.

The full local comparison retains 2,425 original HttpFoundation cases, 4,657 assertions and 14 inventoried optional skips in each backend. The supplemental suite contains 1,927 cases and 6,385 assertions. Rust quality gates, 25 Python guards and the scoped PHP style check pass. Normal and authoritative Composer loading pass the same 748 isolated CLI scenarios per backend/autoload mode, plus four cold/warm kernel CLI runs. Each normal FPM worker handles 459 requests, with a separate four-request fallback pool. The 17 MongoDB requests run in both modes. Authoritative generation reports 8,461 classes without ambiguity, and normal autoload resolution is restored and checked afterwards.

## Request matcher runtime policy

Six native helpers implement runtime policy for ChainRequestMatcher, MethodRequestMatcher, SchemeRequestMatcher, PortRequestMatcher, HeaderRequestMatcher, QueryParameterRequestMatcher and IpsRequestMatcher.

| Helper | Native responsibility | PHP/Zend boundary |
| --- | --- | --- |
| `symfony_rust_matcher_chain` | Ordered traversal, truth conversion and early rejection without advancing the iterator | Scoped property reads, virtual matcher calls and iteration scope/diagnostics for non-array sources |
| `symfony_rust_matcher_member` | Empty-rule guard, method/scheme selection and strict membership | Direct Zend virtual calls, scoped list access and invalid-list diagnostics |
| `symfony_rust_matcher_port` | Strict comparison after both operands are evaluated | Direct Zend virtual call and scoped expected-port access |
| `symfony_rust_matcher_headers` | Empty guard, snapshot traversal, live element references and short-circuit policy | Fresh request header-bag reads and virtual has calls |
| `symfony_rust_matcher_query` | Empty guard, namespace call-site cache, operand order and byte-exact set inclusion | Query property hooks, engine string comparison for mixed values and namespace overrides |
| `symfony_rust_matcher_ips` | Empty guard and null-only client-address fallback | Virtual request access and the existing IpUtils entry point |

Method, scheme and port calls retain reference returns until the comparison reads them. A request subclass can return a reference which a later magic rule getter changes; copying that value earlier would change the result. Membership rereads its configured list after the request method runs. Header and chain traversal keep an array snapshot while observing later changes through element references. A rejected matcher does not advance its generator, and temporary result objects are released before the next decision.

Query matching builds a Rust HashSet from raw string bytes and PHP integer spellings. It keeps case, embedded NULs, non-UTF-8 bytes and the difference between 01 and 1. Mixed values continue through Zend's array_diff conversion so warnings, Stringable callbacks and failures keep their original behavior. A namespace override retains the complete original PHP call, including reference arguments, while late function declarations respect the original call-site cache. The parameter array is captured before accessing the query bag, and referenced entries are read after that access.

The slice adds 48 boundary cases with 103 assertions and 18 isolated process cases with 162 assertions. These include fresh property reads, reference-returning virtual methods, iterator errors and release, namespace functions, exact warnings, invalid lists, temporary destruction and sensitive native argument groups. Ten FPM exchanges compare ordered short-circuiting, HEAD matching, strict port types, required headers/query keys, trusted proxy addresses, exceptions and subsequent recovery in the same worker. They verify the native routes and release each request object.

Thirty-two restored implementation mutations verify empty guards, strict comparison, reference returns, operand order, fresh reads, short-circuiting, live references, temporary destruction, binary and integer query keys, namespace resolution, null addresses, sensitive arguments and native routing for all seven classes.

The full local PHP/native comparison retains 2,425 original HttpFoundation cases, 4,657 assertions and 14 inventoried optional skips in each backend. The supplemental suite contains 1,993 cases and 6,650 assertions. EventDispatcher, DependencyInjection, HttpKernel and kernel lifecycle comparisons also pass with unchanged test identities and assertions. Rust formatting, Clippy, rustdoc, dependency checks, the release build, 25 Python guards and scoped PHP style checks pass on macOS arm64 with PHP 8.5.6.

Normal and authoritative Composer loading pass the same 766 isolated CLI scenarios per backend/autoload mode, plus four cold/warm kernel CLI runs. Each normal FPM worker handles 469 requests, with a separate four-request fallback pool. The ten new matcher requests run in both modes. Authoritative generation reports 8,461 classes without ambiguity, and normal autoload resolution is restored and checked afterwards. Compilation and temporary service data used a private RAM volume because the local disk was nearly full; the verified release extension and reports were saved before restoring the normal directories and removing that volume.

All original tests and previously committed supplemental tests remain unchanged.

## Request matcher list construction

MethodRequestMatcher, SchemeRequestMatcher, HeaderRequestMatcher, QueryParameterRequestMatcher and IpsRequestMatcher share the list helper. Only MethodRequestMatcher uses the HEAD helper.

| Helper | Native responsibility | PHP/Zend boundary |
| --- | --- | --- |
| `symfony_rust_matcher_list` | Select the native path per constructor, map method/scheme case, flatten string chunks in order and preserve duplicate and empty tokens | Typed reducer, PCRE, mixed conversions and namespace overrides |
| `symfony_rust_matcher_head` | Check for an exact GET without HEAD in one scan, with separate reads for overloaded properties | Scoped reads, typed assignment, overloaded property operations and the final append |

A single string goes directly to the typed splitter after case conversion, without an intermediate list. For array inputs the original reduction merges every previous token into another array at each step. For ordinary string arrays the extension passes an empty prefix to the typed PHP splitter and appends each returned token to one Zend array. This avoids repeated copying of the growing prefix. String case conversion uses ASCII byte operations, preserving NULs and invalid UTF-8 bytes. The entire method or scheme list is converted before the first split. Empty input makes no PCRE call. An empty string still produces a token.

The constructor caches the outer function resolution independently for each class. When array_map or array_reduce is overridden, the original expression runs in its PHP scope. The reducer is passed as a first-class callable expression to preserve the error when a custom array_reduce requires a reference. Mixed inputs keep PHP conversions, notices and callback order, including changes to later entries through references. A custom merge or split receives the actual accumulated prefix through Zend reduction. The original typed closure retains PHP call-site behavior under OPcache and the PCRE error state.

Assignment occurs after successful reduction. A failed conversion leaves the previous rules intact when a constructor is called again. Method normalization publishes its list before deciding whether to add HEAD. An exact MethodRequestMatcher uses one strict byte scan. Subclasses keep two separate reads because a magic getter can change the second result. The borrowed list is released before PHP appends to the property.

The new boundary file covers 53 cases with 77 assertions. Another 28 isolated process cases add 252 assertions. Original PHP, the PHP fallback and the native extension agree on the results in each environment. The warm namespace scenario deliberately records separate results for isolated CLI and FPM with OPcache. PHP can resolve a late split or merge override in a new reducer closure under FPM even when the CLI retains the previous resolution. A keyed split override checks the difference between replacing string keys and renumbering integer keys.

The implementation mutation checks cover case mapping, raw bytes, mixed inputs, namespace resolution, prefix copying, duplicate tokens, both HEAD guards, strict matching, sensitive parameters, constructor routing, appending and reference diagnostics.

The tests detected 24 implementation mutations before optimization. Six follow-up mutation checks also caught the intended errors. All 81 new cases passed after restoring the implementation. A separate local comparison repeated 12,500 constructions across the five matchers with OPcache disabled and enabled. The original constructors, PHP fallback and native path agreed on the resulting properties, exceptions, warnings and PCRE error state.

The full comparison on macOS arm64 with PHP 8.5.6 covers 2,425 HttpFoundation cases with 4,657 assertions and 14 unchanged optional skips per backend. The supplemental suite passes 2,074 tests with 6,979 assertions in each mode. All 8,825 protected upstream files and the previously committed supplemental tests remain unchanged.

For each backend, both normal and authoritative Composer loading pass 794 isolated CLI scenarios and four cold and warm kernel runs. Each normal FPM worker serves 497 requests. A separate fallback pool handles four more. The results match across both autoload modes. Composer builds an authoritative map of 8,461 classes without ambiguity. The runner restores and checks normal loading afterwards.

### Constructor measurements

These local medians are nanoseconds per construction on macOS arm64 with PHP 8.5.6, CLI OPcache enabled and the release extension. The reference loads the PHP constructors from `8237568146`. Five separate processes per backend alternate execution order. Each process warms the case before timing only construction with hrtime. The string input is `get`. Arrays contain repeated `get, post` strings. The four sizes use 20,000, 10,000, 600 and 20 timed constructions per process respectively.

| Input | PHP method | Native method | PHP header | Native header |
| --- | ---: | ---: | ---: | ---: |
| One string | 300 | 598 | 208 | 427 |
| 4 entries | 902 | 2,376 | 680 | 1,788 |
| 64 entries | 23,864 | 26,388 | 21,208 | 19,789 |
| 1,024 entries | 3,497,681 | 408,533 | 3,415,150 | 308,460 |

The native path costs more for a short list. For a single method, bypassing intermediate arrays and avoiding callbacks on the exact class reduced native time from about 1,251 ns to 598 ns, compared with about 300 ns for PHP. Large lists benefit from avoiding repeated prefix copies. These measurements do not establish an application speedup.

## Request matcher patterns and expression context

| Helper | Native responsibility | PHP/Zend boundary |
| --- | --- | --- |
| `symfony_rust_matcher_pattern` | Frame raw pattern bytes with braces and the host or router modifiers | Scoped property reads, URL decoding and PCRE |
| `symfony_rust_matcher_path` | Decode once, compare simple literals and select the current compiled pattern | Original PHP function binding, scoped getter, PCRE compilation and diagnostics |
| `symfony_rust_matcher_cache` | Bound and store framed pattern strings by their exact source | Request-local PHP arrays and construction of a fresh PCRE call for each subject |
| `symfony_rust_matcher_prepare` | Recognize reusable string rules and reject lazy bags, references and oversized inputs | PHP owns one previous rule array and its frames |
| `symfony_rust_matcher_attribute_map` | Pair prepared rules with current data, preserve numeric and binary keys and stop on failure | Zend array reads, value ownership and PCRE |
| `symfony_rust_request_direct_host` | Normalize ordinary DNS names with an optional port | PHP checks exact classes, proxy and host policy, then falls back to full host handling if necessary |
| `symfony_rust_matcher_attributes` | Traverse rules in order, reject non-string values and stop at the first mismatch | Virtual bag lookups, pattern conversions, namespace overrides and engine diagnostics |
| `symfony_rust_matcher_context` | Build the six expression inputs in order and snapshot each return value | URL decoding, attribute access, ExpressionLanguage evaluation and the typed boolean return |

Host matching uses `i`. Path and attribute matching use `sD` so the dot matches a newline and the dollar anchor requires the end of the subject. Path decoding runs once and preserves literal plus signs. The host matcher and the [path matcher](#path-request-matching) pass a pattern expression directly to namespace overrides of `preg_match`. This preserves the diagnostic when a namespace override requires its first argument by reference.

The host matcher keeps at most 64 framed patterns of up to 4,096 bytes each. The next eligible insertion resets a full cache. The path matcher retains at most two source and pattern pairs per request. The [attribute matcher](#attribute-matchers-and-expression-paths) now shares a 64-rule budget among up to eight prepared sets. Every cached set requires source array identity. The paired reader handles packed and sparse arrays, skips undefined slots and owns its inputs before calling PCRE. Namespace replacements, invalid patterns, lazy reads and live references preserve the original order.

Attribute traversal reads the current rule before querying the request's current bag. Replacing the list does not redirect an active traversal. A later element held by reference can still change. A missing or non-string attribute stops traversal before converting the pattern or resolving `preg_match`. Rust caches global function selection at the first actual match, before a pattern object's string conversion can declare a new function. The custom function path retains PHP argument references.

The [expression matcher context](#expression-matcher-context-construction) selects the evaluator and expression before reading inputs. The ordered reader snapshots values returned by reference. By-value getters can use the direct Zend array builder after namespace resolution. Exceptions stop further reads. PHP validates the expression result against the public boolean return type.

For concrete requests, method reads reuse the existing cached method. The client address can come straight from the server bag without a proxy or subrequest mask. The host and authority paths share DNS normalization and the existing PCRE validator. They check trust settings after the bag reads because initialization can install a policy. Unusual authorities, IP literals, trusted hosts, proxies and subrequests retain full processing.

`IsJsonRequestMatcher` forwards the request content directly to `json_validate`. Its codec and diagnostics stay in PHP.

The 35 boundary cases cover byte strings, non-string attributes, references, reentrant construction, ordered reads and request lifetime. Another 34 cases run in isolated processes and on a reused FPM worker. The original implementation, PHP fallback and native path agree on all 34, including the late decoder case under OPcache. The tests detected 15 deliberately introduced implementation errors. Restoring the implementation returned all 69 tests to their expected results with 366 assertions. A separate local comparison repeated 10,000 calls across the four matchers with OPcache off and on. Results, context values, exceptions, warnings and PCRE error codes agreed.

The additional 33 cases cover cache bounds, key identity, stale references, replaced bags, lazy policy changes, reentrant matching and request lifetime. They pass with 129 assertions per backend. In a private build, the tests detected nine implementation mutations affecting modifiers, entry and byte limits, reference handling, match results, packed keys, DNS normalization, context order and the rule count. Restoring the source returned the targeted suite to 223 tests and 762 assertions.

Rust prepares the patterns using Zend keys and checks the identity of the rule array before reusing a multi-rule plan. An equal array can contain live references. On a hit, one native call handles the check and the match for an ordinary request and parameter bag. For overridden getters, Rust returns the prepared patterns to the calling PHP method. It reads the live bag for each key and immediately runs PCRE, so a getter can replace the bag or stop the match.

The direct read uses declared property metadata for the exact classes and excludes lazy objects, uninitialized slots and read hooks. Rust holds a copy of the attribute array across PCRE calls. Mutable rules and namespace overrides keep the ordered callback path. For expression matching, Rust builds the six field names once per request. Zend duplicates this map of nulls for each evaluation and copies the request and five freshly read inputs into it. The shared map contains no application values.

The additional 19 tests pass with 98 assertions per backend. They cover key identity, getter references, changing bags, property hooks, early failures, recursive matches, error order and object lifetime. The four targeted matcher suites detected eight defects in a private build and passed all 121 tests with 593 assertions after restoration. A local comparison against the original PHP sources repeated 8,192 virtual matches with both CLI OPcache and PCRE JIT independently on and off. Results, read order, warnings and PCRE error state agreed across all four combinations. Weak maps were empty at each of 16 checkpoints per run. A second comparison covered 10,000 mixed matches with varying PCRE limits.

The 20 short rule and expression cases pass with 118 assertions against the original PHP sources, the fallback and the extension. The five focused suites caught eight injected defects in isolated builds and passed all 141 tests with 711 assertions after restoration. The three implementations also agreed on 16,384 expression evaluations with CLI OPcache off and on and in a single PHP-FPM worker per implementation. Each worker served 64 requests with 256 evaluations each and passed 128 object lifetime checks.

For attributes, Rust can now run a compiled pattern from PHP 8.5’s PCRE cache. The Zend helper uses the [locale and pattern key](https://github.com/php/php-src/blob/php-8.5.6/ext/pcre/php_pcre.c#L538-L579) and holds the entry only during [PHP’s match operation](https://github.com/php/php-src/blob/php-8.5.6/ext/pcre/php_pcre.c#L1046-L1058). PHP still processes every subject and applies the current limits. Cache misses use the regular `preg_match` handler, preserving compilation warnings. Calls with a Zend observer or an internal execution hook follow that handler too.

The direct lookup is limited to PHP 8.5 builds with PCRE2 headers. The build uses PHP’s include paths and optionally discovers system headers with `pkg-config`. Other builds keep calling the internal PHP function. Both paths use PHP’s own PCRE engine.

Expression matching now passes the current request separately from a reusable pair containing the PHP reader and an empty context. Rust calls the reader through Zend with its own receiver and scope. The field values, return slot and callback state belong to one invocation, including during recursion or a suspended fiber. Both older calling conventions still work.

The 15 new cases pass with 141 assertions against the original PHP sources, the fallback and the extension. They exercise cache eviction, locale changes, limits, warnings, bound readers and suspended fibers. The six focused suites detected seven injected defects. They passed all 156 tests with 852 assertions after restoration and in a separate build with direct PCRE cache access disabled.

A separate three-way comparison matched 65,536 attribute checks across four locales with changes to JIT settings, backtracking limits and subjects. It compared results, warnings and PCRE error state in CLI with OPcache off and on and in a single PHP-FPM worker per backend. Each worker served 64 requests and passed 128 lifetime checks. The expression comparison also agreed on 16,384 evaluations in each configuration. Separate Zend observer and internal execution probes recorded the same 224 calls to `preg_match` in order, with CLI OPcache off and on.

On macOS arm64 with PHP 8.5.6, the two backends agree on 2,425 HttpFoundation cases, 4,657 assertions and 14 inventoried optional skips. The supplemental suite passes 2,497 tests with 9,413 assertions per backend. Normal and authoritative Composer loading each pass 913 isolated CLI cases, four kernel runs, 616 requests in a single FPM worker and four requests in the fallback pool for each backend. The authoritative map contains 8,461 classes without ambiguity. Normal loading is restored and checked. All 8,825 protected upstream files and the previously committed supplemental tests remain unchanged.

### Matcher measurements

The [benchmark command](README.md#url-resolution-and-performance) uses PHP 8.5.6 on macOS arm64 with CLI OPcache and the release extension. Each of seven alternating process pairs checks 100 warm calls and times 10,000 operations per case. The PHP reference is the original component at `42c5c3beed`. The table shows medians in nanoseconds per operation.

The ordinary request points to `https://example.test/foo%20bar` and holds 32 string attributes. The virtual request and its bag override the getters. Alternating cases time two different matching patterns on the virtual request as a pair. The expression evaluator checks the inputs without parsing an expression. Timings include method dispatch and the benchmark closure.

| Case | PHP (ns) | Native (ns) | Native time / PHP time |
| --- | ---: | ---: | ---: |
| Host | 557.5 | 415.6 | 0.75 |
| Path | 144.1 | 135.4 | 0.94 |
| One attribute | 147.8 | 153.1 | 1.04 |
| 32 attributes | 2,936.4 | 1,622.8 | 0.55 |
| Expression context | 914.3 | 850.2 | 0.93 |
| Virtual host | 121.7 | 110.2 | 0.91 |
| Virtual path | 139.4 | 130.0 | 0.93 |
| Alternating hosts | 230.5 | 210.2 | 0.91 |
| Alternating paths | 273.7 | 265.4 | 0.97 |
| Virtual attribute | 128.1 | 129.0 | 1.01 |
| Virtual 32 attributes | 2,500.6 | 2,123.4 | 0.85 |
| Virtual expression | 249.8 | 382.9 | 1.53 |

Compared with revision `85a9c3fd1b`, matching 32 attributes on an ordinary request went from 2,089.8 to 1,622.8 ns with the extension. PHP took 2,936.4 ns. Building an expression context went from 888.2 to 850.2 ns on an ordinary request and from 425.0 to 382.9 ns on a subclass. PHP took 914.3 and 249.8 ns respectively. The standard matcher cases without a gain were one attribute, virtual attribute and virtual expression.

The optional `--attribute-sizes` run adds a separate process for each backend in every pair. It matches a distinct anchored pattern per key. Before timing, the runner changes the last value, checks rejection and restores the original value. The map uses an ordinary parameter bag. The virtual case overrides `get()` on the bag while keeping the request unchanged. These calls run directly in the timing loop.

With distinct patterns, the ordinary two-rule case took 229.7 ns with the extension and 251.2 ns with PHP. For 64 rules, the native median went from 4,618.2 to 3,632.8 ns on an ordinary bag. The PHP median was 8,284.7 ns. The extension led in all seven process pairs for the ordinary two-rule and 64-rule cases and for the standard 32-attribute case. Additional cases without a gain were map 1, virtual 1 and virtual 2.

| Case | PHP (ns) | Native (ns) | Native time / PHP time |
| --- | ---: | ---: | ---: |
| Map 1 | 125.6 | 129.1 | 1.03 |
| Virtual 1 | 122.6 | 123.9 | 1.01 |
| Map 2 | 251.2 | 229.7 | 0.91 |
| Virtual 2 | 245.8 | 258.2 | 1.05 |
| Map 4 | 491.8 | 349.3 | 0.71 |
| Virtual 4 | 465.4 | 437.1 | 0.94 |
| Map 8 | 965.3 | 554.4 | 0.57 |
| Virtual 8 | 918.6 | 766.5 | 0.83 |
| Map 16 | 1,956.7 | 1,008.4 | 0.52 |
| Virtual 16 | 1,852.6 | 1,455.7 | 0.79 |
| Map 24 | 2,951.8 | 1,458.2 | 0.49 |
| Virtual 24 | 2,782.3 | 2,106.6 | 0.76 |
| Map 32 | 3,985.8 | 1,878.2 | 0.47 |
| Virtual 32 | 3,751.1 | 2,756.4 | 0.73 |
| Map 48 | 5,913.5 | 2,679.0 | 0.45 |
| Virtual 48 | 5,593.9 | 4,065.0 | 0.73 |
| Map 64 | 8,284.7 | 3,632.8 | 0.44 |
| Virtual 64 | 7,841.9 | 5,535.7 | 0.71 |

An exploratory run before these changes used three pairs of 3,000 operations. The extension took 4,154 ns for host matching and 23,347 ns for 32 attributes on the ordinary request. The ratios in the table use only the seven new paired runs. These measurements do not establish application throughput.

A separate local CLI stress check reused a process for 131,072 successive requests with unique hosts, paths and attributes. Each request ran a host matcher, a path matcher, one and two attribute rules and an expression matcher three times each. Every 8,192 requests, a WeakMap showed that all tracked requests, matchers, bags, payload objects and evaluators had been released. From the second checkpoint to the last, PHP-reported live memory rose by 160 bytes in both processes. The final readings were 803,976 bytes with the extension and 717,576 bytes for the pinned PHP sources. These figures cover the Zend heap in this scenario and exclude native allocations outside Zend.

## URI signing and verification

`UriSigner` keeps its PHP entry points, the optional version passed through the argument list, the expiration deprecation and the exception classes used by `verify()`. The extension exposes eleven signer functions. All parameters carry `SensitiveParameter`.

| Helper | Native responsibility | PHP/Zend boundary |
| --- | --- | --- |
| `symfony_rust_uri_secrets` | Reject an empty list or a strict empty string, including a second read for overloaded properties | Array reindexing, typed publication, default interval creation and exceptions |
| `symfony_rust_uri_sign` | Check the hash name before the expiration name, format integer timestamps and publish expiration before signing with the first secret | Property access, query operations, the clock, date formatting and scoped assignments |
| `symfony_rust_uri_build` | Assemble the canonical URL as bytes, preserving network paths, credentials, explicit zero components and empty fragments | URL parsing, string-key sorting, query encoding and conversions of nonstandard components from PHP overrides |
| `symfony_rust_uri_builtin_parser` | Check whether the original PHP URL parser is active | Preserve disabled functions and namespace overrides |
| `symfony_rust_uri_builtin_digest` | Check the four signing codecs on first use in this request | The PHP static stores only the resolution decision |
| `symfony_rust_uri_builtin_query` | Check the query and digest functions after the original call sites resolve | Store a boolean in the current request |
| `symfony_rust_uri_signed` | Sort and encode a flat string query once, then insert the signature | Decline unsupported inputs before any callback and use the scoped signing adapter |
| `symfony_rust_uri_digest` | Compute HMAC-SHA256 and encode its URL-safe signature | The original key order, type checks and comparison remain in effect |
| `symfony_rust_uri_payload` | Append a NUL delimiter and the version when supplied, including the empty string | PHP HMAC-SHA256 with raw output, Base64 encoding, padding removal and alphabet conversion |
| `symfony_rust_uri_request` | Join the authority, base URL, path and raw query in evaluation order | Server bag reads, virtual getters and non-string query conversion |
| `symfony_rust_uri_verify` | Distinguish missing, invalid, expired and valid signatures. Traverse the secrets until one matches and consult the clock only after a match | Suppressed query-parser warnings, namespace overrides, `hash_equals`, mixed expiration comparison and public error mapping |

The digest path uses RustCrypto HMAC-SHA256 with the raw key. A supplied version adds a NUL delimiter even for an empty token. The authenticator consumes these byte slices separately. Unpadded URL-safe encoding writes into a fixed 43-byte buffer before creating the PHP result. Rust keeps no cache of keys, authenticators or signatures. The scoped adapter calls `hash_equals`. The direct path uses the same PHP engine comparison primitive. An override or a disabled function keeps the original PHP codec path.

When verification uses the builtin URL parser, it first reads the query alone. Missing signatures return before callback setup. For signed input it parses all URL components and restores the query reference so a custom `parse_str` can observe the canonical value. An overridden URL parser receives the original single argument. Canonical URL assembly reserves space for the host, path and query before copying their bytes.

The supplied hash must be a non-empty string before any padding is removed. Verification rebuilds the unsigned URL without the signature parameter. It accepts both supported Base64 alphabets. Invalid signatures take precedence over expiration. An expiration equal to the current timestamp is expired. A clock is unnecessary for an authenticated URI without an expiration.

Each request retains its own function resolution. A late override of `array_any` applies if no earlier verification reached the secret list. A reusable PHP closure keeps trim and translation resolution stable under OPcache. The per-call comparator follows the original PHP closure behavior, which can resolve a late `hash_equals` override differently in CLI and FPM. The two expectations are recorded separately. No closure cached across calls captures a signer, clock, secret or request.

PHP owns query parsing and input limits. The scoped adapter also retains PHP sorting and encoding. During signing, a query-parser warning remains visible. Verification suppresses the warning. Replacing a secret list during iteration leaves the active list intact, while changes to a referenced later entry remain observable. The request authority can itself be returned by reference and changed by the base URL getter before concatenation.

The 42 boundary tests and 34 isolated process tests pass with 446 assertions per backend. The tests detected 19 deliberately introduced implementation errors. Restoring the implementation returned all 76 cases to their expected results. A separate local comparison covers 5,000 deterministic URI scenarios with CLI OPcache disabled and enabled. The original implementation, fallback and native path agree on signed bytes, verification outcomes, clock reads, warnings and exception classes and messages. The comparison omits the call-site path and line appended to argument type errors. A separate HttpKernel check signs fragment URLs in each implementation and consumes them in the other. In both directions, the controller handles current and rotated signatures. FragmentListener rejects expired and unsigned GET requests and a signed POST with HTTP 403. The next valid request succeeds.

The additional digest suite covers 38 cases with 87 assertions, bringing signer coverage to 114 tests and 533 assertions per backend. The cases include a fixed HMAC vector, block and padding boundaries, binary strings, a late query reference, disabled functions and sensitive parameters. Eight deliberately broken variants of the extension failed the tests. The restored extension passed all 114 cases. The 5,000-scenario comparison with the original implementation, the CLI and FPM probes and the cross-backend kernel checks pass after optimization.

### URI signer measurements

The command in `rust/README.md` loads the pinned PHP sources at `42c5c3beed` and the release extension in seven alternating process pairs with CLI OPcache. Each process warms a case with 100 calls and times 10,000 calls using `hrtime`. The test URL is `https://example.test/items/42?b=two&a=one`. A fixed clock, integer expiration, two secrets and version token exercise signing and rotation. Checks use prebuilt URI strings. The benchmark checks the signed bytes against an independent fixed expectation.

| Case | PHP (ns) | Native (ns) | Native time / PHP time |
| --- | ---: | ---: | ---: |
| Sign with the first secret | 3,335.5 | 2,611.5 | 0.78 |
| Check the first secret | 3,665.8 | 3,351.6 | 0.91 |
| Check the second secret | 5,648.9 | 3,835.2 | 0.68 |
| Missing signature | 459.8 | 443.5 | 0.96 |
| Wrong version | 5,487.1 | 3,389.0 | 0.62 |

Signing took 2,611.5 ns with the extension and 3,335.5 ns with PHP. A missing signature took 443.5 ns with the extension and 459.8 ns with PHP. This short operation varied between runs.

The initial port took 4,588 ns to sign and 5,000 ns to check the first key on this machine. That earlier comparison used a different reference revision. The ratios above use only the current paired runs. The strict benchmark reports each slower case separately.

## Canonical signed URLs

For a plain `UriSigner`, the first successful signing or authenticated verification in a request resolves the PHP functions used by that operation. Signing and verification keep separate decisions. The extension can then sort the query keys as byte strings and apply PHP form encoding once. Signing with an integer timestamp inserts the 43-byte signature at its sorted position before the fragment. It reuses the bytes covered by the HMAC. Spaces become `+`, a literal plus becomes `%2B` and a tilde becomes `%7E`.

The [Rust implementation](src/http_foundation/uri_signer/canonical.rs) accepts dense arrays of at most 64 string fields with distinct, simple parameter names for the hash and expiration. Subclasses, nested data, integer keys, unsupported types and function overrides keep the scoped adapters. A declined operation returns control before invoking any callback. PHP retains parsing, warning handling, exception mapping and the clock comparison.

Verification accepts both Base64 alphabets and trailing padding. Rust reads the current secrets in order and calls `php_safe_bcmp` for each candidate until one matches. Only an authenticated URL with an expiration can reach the clock. The PHP closure captures no signer, clock or secret. No URL, secret or computed signature is cached between calls.

The [additional checks](tests/UriCanonicalTest.php) cover all byte values, ordering, key rotation through references, a suspended clock, malformed input and fallback. An isolated build that encoded spaces as `%20` failed two tests. The original, PHP adapter and extension agreed on 13,192 generated cases in each of three CLI configurations (OPcache disabled, enabled and tracing JIT). A single PHP-FPM worker per backend processed 64 requests of 256 sequences each, both with and without preloading the adapters.

The table reports warm median nanoseconds per operation on macOS arm64 with PHP 8.5.6, CLI OPcache and release builds. Eleven rounds of 15,000 operations alternated backend order. The PHP reference is `42c5c3beed`. The previous extension is `042f1ae071`. Use `--uri-canonical` with the [benchmark runner](tools/benchmark-http-foundation.py) for the [14 additional cases](benchmarks/uri-canonical.php).

| Operation | PHP | Previous extension | Current extension | PHP / current |
| --- | ---: | ---: | ---: | ---: |
| Sign | 3,448.2 | 2,710.5 | 1,080.3 | 3.19 |
| First key | 3,785.0 | 3,753.0 | 2,080.2 | 1.82 |
| Second key | 5,837.5 | 3,945.4 | 2,326.1 | 2.51 |
| Wrong version | 5,701.2 | 3,465.1 | 1,962.5 | 2.91 |
| Missing signature | 478.7 | 456.3 | 461.9 | 1.04 |
| Sign binary data | 3,030.5 | 2,601.6 | 1,032.2 | 2.94 |
| Verify binary data | 3,303.7 | 3,236.2 | 1,877.2 | 1.76 |
| Sign 16 fields | 6,869.9 | 5,879.9 | 3,155.6 | 2.18 |
| Verify 16 fields | 6,099.6 | 5,534.4 | 3,865.8 | 1.58 |
| Legacy alphabet with rotation | 4,391.4 | 2,797.6 | 1,321.0 | 3.32 |
| Exact deadline | 2,996.0 | 2,893.1 | 1,566.4 | 1.91 |
| New signer in a warm request | 3,180.1 | 3,154.1 | 1,830.8 | 1.74 |

The extension had a lower median than PHP for 19 of 19 signer cases. A missing signature still returns before canonicalization. Its median moved by 5.6 ns compared with the previous build. The separate five-round comparison of 3,000 operations per round retained all 617 earlier cases and measured lower extension medians in 624 of 631. The component performance gate remains open.

## URL resolution

The public `UrlHelper` signatures are unchanged. The PHP fallback preserves the original guard behavior. The early guards leave URLs containing `://` and network paths untouched. The PHP fallback for absolute generation also calls PCRE for a leading scheme. Relative generation keeps its own rules. A main request takes precedence over a routing context, including during subrequests. An aware provider is queried for the current context on each call that needs it.

| Operation | Rust work | PHP and Zend behavior preserved |
| --- | --- | --- |
| `symfony_rust_url_request` | Split the raw request URI at the first question mark, select the front controller suffix, preserve or replace the query, find the directory and dispatch the final request getter | Main request access, virtual getters, namespace overrides, string conversions and exception identity |
| `symfony_rust_url_context` | Select the port, join the authority, base URL, path, query and fragment, preserve the slash rules for current references | The second nonstandard port read, overrides, missing offset warnings, lazy objects and references |
| `symfony_rust_stack_main` | Read index zero on a concrete nonempty stack without allocating callbacks | Subclass and sparse stack semantics |
| `symfony_rust_request_direct_authority` | Combine transport, ASCII host normalization and simple port selection for ordinary requests | Existing host validation, proxy configuration, subrequest masks, trusted hosts and invalid-host handling |
| `symfony_rust_request_relative_uri` | Locate the last common slash and count remaining source directories without allocating two segment arrays | The first segment escape rule, trailing slash and raw byte behavior |

An empty or zero query survives when copied from a raw request URI. A context uses PHP truthiness and drops both. The context optimization reads private fields by name only on the exact, initialized 8.3 class when its string operations have resolved to the builtins. The extension stores no property address or URL between calls. A missing field, a lazy object, a subclass or an unresolved function uses the getter path. Unkeyed reads on concrete `ServerBag` and `HeaderBag` instances return the existing Zend array directly. Keyed reads and subclass property hooks retain their existing policy.

The authority optimization requires concrete request and bag classes, empty trusted proxy and host configuration and no subrequest mask. It still calls the same host validator. The general path handles IP literals, complex ports, nonstandard server data and host failures. A header or server change is visible on the next call.

The request-specific function caches stay in PHP static variables. OPcache can share the resolution of two `str_starts_with` or `substr` calls in a single scope. The native bridge keeps the related calls together. The original CLI and FPM results differ for three late overrides. The fixtures record each environment independently.

Rust now borrows the path and query from one request URI. It joins URLs of up to 256 bytes on the stack before handing the result to Zend. Larger URLs use a buffer sized for the complete result. PHP invokes the first directory slice to preserve the namespace lookup shared with the front-controller case under OPcache. After resolving the built-in string functions, Rust finds the last slash and handles the no-slash case directly.

A small Zend bridge resolves public methods on the current receiver with zero or one argument. When a getter returns a reference, Rust copies the current value before the next call. For an ordinary RequestContext, the bridge looks up private fields in the current class metadata without building a PHP properties table. No callback runs while Rust borrows those values. The extension retains no object, field address or result between calls. The private PHP helper methods initialize the operation arrays once per PHP request.

The original URL suites add 47 boundary cases and 51 isolated processes with 565 assertions per backend. They detect 24 deliberate implementation errors. Restoring the implementation restores all 98 results. A separate comparison with the pinned PHP sources checks five observations per scenario across 5,000 deterministic scenarios, with CLI OPcache disabled and enabled. The original, fallback and native paths agree, including binary strings, live context changes, invalid hosts, PCRE state, warnings and exceptions. All 51 process scenarios also agree with the original under a persistent FPM worker.

The additional 22 boundary tests pass with 83 assertions per backend. They cover empty, binary and long paths, typed references, nested calls, partially initialized contexts, lazy proxies, exceptions and recovery. The suites detected all nine defects injected into a private build. After restoring the source, the targeted URL and request stack suites passed 132 tests with 690 assertions. A separate local comparison matched the original PHP implementation in 16,384 scenarios with CLI OPcache off and on. At each of 16 checkpoints per run, weak maps confirmed that the tracked objects had been released.

### URL measurements

The command in `rust/README.md` loads HttpFoundation from `42c5c3beed` for the reference. These are local medians on macOS arm64 with PHP 8.5.6, CLI OPcache and the release extension. Each backend runs in seven fresh processes in alternating order. Each process checks 100 warm calls and times 10,000 calls per scenario. The main request points to `https://example.test/dir/page?a=1`. The context cases use an empty stack. The fixed cases isolate the cost of calling a stack and request subclass with minimal getters. The early return uses a network path.

| Case | PHP (ns) | Native (ns) | Native time / PHP time |
| --- | ---: | ---: | ---: |
| Stack main | 52.8 | 80.0 | 1.52 |
| Stack empty | 39.0 | 47.3 | 1.21 |
| Early | 63.9 | 69.1 | 1.08 |
| Absolute | 1,740.2 | 695.5 | 0.40 |
| Sibling | 1,998.1 | 1,103.1 | 0.55 |
| Fragment | 2,091.3 | 975.8 | 0.47 |
| Relative | 447.0 | 277.8 | 0.62 |
| Context | 358.4 | 322.6 | 0.90 |
| Context fragment | 383.7 | 337.6 | 0.88 |
| Fixed root | 172.8 | 264.9 | 1.53 |
| Fixed sibling | 239.9 | 328.9 | 1.37 |
| Fixed fragment | 344.6 | 421.6 | 1.22 |
| Fixed relative | 110.9 | 199.4 | 1.80 |

A routing context without a request took 322.6 ns with the extension and 358.4 ns with PHP. URL and stack cases without a gain were stack main, stack empty, early, fixed root, fixed sibling, fixed fragment and fixed relative.

Revision `3f96095bac` reduced the native context and context fragment medians to 322.9 ns and 334.8 ns, respectively. With overridden getters, fragment resolution fell from 839.2 to 419.3 ns on that revision. The ratios in the table use the current paired PHP measurements.

In the preceding matcher revision, 35 of the 48 URL, signer and matcher cases had lower medians. The [targeted cache measurements](#targeted-cache-measurements) include a new run of the same scenarios.

## URL guards and virtual methods

After the first PHP call to each guard, Rust recognizes network paths and the three-byte URL separator. Absolute generation also recognizes ASCII schemes. A scan can skip three bytes when the third byte can neither begin nor end the separator. It skips two on a colon and one on a slash. A scheme scan falls back to PHP for non-ASCII candidates, nondefault PCRE limits or a pending PCRE error. Inputs above 4,096 bytes and observed calls retain the original PHP checks.

Each method has its own request-local binding state. The first call reaching an unqualified function runs in the original PHP scope, so a namespace override registered partway through a request sees the same call sites as in Symfony. The state resets on request initialization. It contains no PHP pointer. A custom function may rewrite the path by reference, so the PHP fallback checks the value again before passing it to the native resolver.

| Entry point | Responsibility |
| --- | --- |
| `symfony_rust_url_plan` | Select the route using the helper and path. A null helper selects relative generation, which never reads the stack inside the planner. |
| `symfony_rust_url_route` | Preserve the three-argument interface for existing callers. Both entry points return null for the PHP guard, zero for scoped dispatch, or the external, root, direct or sibling route. |
| `symfony_rust_url_directory` | Find the last slash, retain trailing slashes and join sibling paths. The first slice still establishes the PHP function binding. |
| `symfony_rust_url_suffix` | Split one snapshot of the request URI and retain or replace its query. Signal when PHP needs to strip the leading slash after a front controller. |

Relative generation takes a snapshot of the main request before its virtual call. For absolute generation the Zend bridge checks the private stack slot and the getter flags without invoking the getter. Lazy objects and reference getters retain scoped calls. The regular path calls virtual methods from PHP in their original order. A regular Zend frame protects the helper and path when the mode argument is invalid. The shared exception check now reads only the current thread's pending exception flag.

### URL planning calls

Zend passes two borrowed arguments to the Rust classifier. The direct entry performs no scalar conversion and invokes no PHP callbacks. PHP retains the stack read, the live request and all virtual methods. With an earlier extension, PHP evaluates the original guard. After PHP has resolved both string functions, the Rust relative path checks the leading slashes and the embedded separator once. It never interprets a bare scheme as an external relative URL.

[Two new tests](tests/UrlPlanTest.php) compare the methods on the same helper and cover overlapping separators, incomplete suffixes, embedded zeroes and the 4,096-byte boundary. They pass with 534 assertions on PHP, the preceding extension and the current build. An isolated build ignoring embedded separators on the warmed relative path failed both cases. The [JIT probe](integration/url-plan.php) checks direct, reflected and named calls and alternates external and local URLs 4,096 times before and after preload.

Each CLI mode matched the pinned component in 48,000 calls using PHP, the preceding extension and the new extension. The comparison checked the result or exception, virtual call order and PCRE error with OPcache off, on and with tracing JIT. Each FPM mode matched in 16,384 calls per backend over 64 requests in a single worker, including namespace overrides installed before or after warmup.

Median nanoseconds per call on macOS ARM64 with PHP 8.5.6 and CLI OPcache follow. Each of 11 alternating rounds used 100 warmup calls and 65,000 measured calls per case. The last column compares the new build with pinned PHP.

| URL case | Pinned PHP | `c7a78fa496` | New plan | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| early | 64.3 | 66.2 | 61.4 | 11/11 |
| absolute | 1747.2 | 296.1 | 293.2 | 11/11 |
| sibling | 2019.0 | 645.6 | 640.5 | 11/11 |
| fragment | 2098.3 | 484.1 | 475.3 | 11/11 |
| relative | 452.5 | 166.0 | 157.7 | 11/11 |
| context | 361.3 | 296.1 | 289.3 | 11/11 |
| fixed root | 172.1 | 151.9 | 146.0 | 11/11 |
| fixed sibling | 245.1 | 226.4 | 219.1 | 11/11 |
| fixed fragment | 347.1 | 259.8 | 253.2 | 11/11 |
| fixed relative | 112.2 | 115.2 | 108.2 | 11/11 |

The full comparison (five rounds of 3,000 operations) recorded lower medians for 640 of 647 cases. The strict check exited with status 1. The remaining cases were `virtual expression`, `inputInitial`, `readerTypes` and `limit reset` at 2, 4, 16 and 64 factories.

### Request-local URL bindings

[The Rust classifier](src/http_foundation/url_guard.rs) now borrows one byte from the [Zend bridge](src/zend_bridge.c) for each direction. The bridge clears both bytes at request startup and shutdown. Its storage is thread-local on ZTS builds. This removes a separate Rust thread-local lookup on each call. Only Rust advances the binding state. No PHP value or function pointer is retained. The first call reaching each check still runs in PHP, and the 4,096-byte limit is unchanged.

[Two process tests](tests/UrlBindingTest.php) resolve the prefix check in one method, then install a namespaced function that changes the path by reference. They alternate two helpers and both method orders. Both tests failed on an isolated build with a shared byte. The release build passed all 131 URL cases with 1,271 assertions. Each backend also passed six successive guard requests in one FPM worker with both ordinary and authoritative autoloading.

A local comparison with pinned PHP covered 48,000 calls per configuration with OPcache off, on, preloaded and running tracing JIT. Return values, exceptions, getter order and PCRE errors agreed. A reused FPM worker matched 16,384 sequences per loading mode. The PHP 8.5.14 debug build also matched the CLI comparison and passed 78 targeted tests before and after preload.

Median nanoseconds per call on macOS arm64 with PHP 8.5.6 and CLI OPcache follow. Each of 11 rounds used 9,400 measured calls from [the existing benchmark](benchmarks/http-foundation.php). The final column counts rounds faster than pinned PHP. The new build had lower medians than PHP on 11 of the 11 URL cases at ordinary startup and 11 of 11 with UrlHelper preloaded.

| Loading | Case | Pinned PHP | `0ec50b799c` | New build | Faster rounds |
| --- | --- | ---: | ---: | ---: | ---: |
| Ordinary | `early` | 63.0 | 64.2 | 59.7 | 11/11 |
| Ordinary | `absolute` | 1,708.3 | 291.8 | 286.8 | 11/11 |
| Ordinary | `sibling` | 1,979.9 | 634.9 | 631.6 | 11/11 |
| Ordinary | `relative` | 445.2 | 157.0 | 153.5 | 11/11 |
| Ordinary | `fixed relative` | 111.4 | 107.2 | 105.6 | 11/11 |
| Preload | `early` | 63.1 | 64.0 | 59.8 | 10/11 |
| Preload | `absolute` | 1,711.7 | 307.4 | 308.3 | 11/11 |
| Preload | `sibling` | 1,979.3 | 661.7 | 656.5 | 11/11 |
| Preload | `relative` | 442.5 | 178.2 | 175.9 | 11/11 |
| Preload | `fixed relative` | 111.1 | 107.5 | 105.7 | 11/11 |

The full macOS comparison measured 715 lower native medians out of 715 in five rounds of 3,000 operations and 715 of 715 in seven rounds of 3,600 operations. Both local runs passed the strict comparison. Verify this revision on Linux before closing the performance check. The separate preloaded comparison still showed two slower RequestStack calls. The main and empty stack reads took 56.3 and 51.1 ns, compared with 53.0 and 39.0 ns in PHP.

### URL arguments and exception traces

The directory and suffix helpers pass borrowed Zend arguments directly to Rust. The directory call keeps its arguments alive across custom PHP operations, including recursive calls. Rust snapshots the prefix and propagates an existing callback exception unchanged. The suffix call combines the request path, query and target after PHP has read the relevant getters.

The [URL probe](integration/url-parts.php) exercises 4,096 iterations per backend under the tracing JIT before and after preload. It checks siblings, preserved and replaced queries, binary data, a front controller without a slash, reference getters and both positional and named arguments. A separate build that discarded the existing query failed this probe. Across 20,231 additional local comparisons per mode, the previous and current helpers returned the same values and exception classes and messages with CLI OPcache off, on and with tracing JIT.

On PHP 8.5.6, frameless calls could expose arguments marked `SensitiveParameter` when `zend.exception_ignore_args=0`. Stack lookup, head and initialization, parameter lookup, session presence, header construction, URL classification and URL assembly now use regular Zend frames. The stack initializer also marks its second argument as sensitive, matching the published declaration. The [trace probe](integration/sensitive-traces.php) triggers ten invalid calls and requires `SensitiveParameterValue` at each sensitive position, with and without preload. It fails on the previous build. All 512 extension functions matched the sensitive parameter lists in the stubs locally.

Median nanoseconds per operation on PHP 8.5.6 with CLI OPcache on macOS ARM64 follow. Eleven alternating rounds used 125,000 operations per backend. The previous extension is `a870358259`. The last column counts rounds below the pinned PHP time.

| URL case | Pinned PHP | Previous extension | With redaction | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| early | 67.2 | 67.6 | 70.6 | 2/11 |
| absolute | 1871.9 | 317.7 | 319.0 | 11/11 |
| sibling | 2205.2 | 717.9 | 692.5 | 11/11 |
| fragment | 2256.5 | 526.6 | 520.1 | 11/11 |
| relative | 490.8 | 171.0 | 175.3 | 11/11 |
| context | 388.5 | 315.3 | 317.7 | 10/11 |
| context fragment | 417.2 | 326.5 | 334.1 | 9/11 |
| fixed root | 184.4 | 158.5 | 159.8 | 11/11 |
| fixed sibling | 260.5 | 255.7 | 238.8 | 10/11 |
| fixed fragment | 369.4 | 287.3 | 272.7 | 10/11 |
| fixed relative | 122.0 | 116.9 | 122.4 | 5/11 |

The four sibling and fragment medians improved relative to the preceding extension. Immediate returns for network paths and the fixed relative path remained above PHP. A separate 11-round check of 72,000 constructions per round kept the three HeaderBag cases faster than PHP, with a small cost relative to the preceding native build. For a single header, the medians were 188.9 ns for PHP, 161.8 ns for the preceding extension and 163.4 ns with argument redaction.

The full local run used five rounds of 3,000 operations and measured lower extension medians in 638 of 647 cases. The strict performance check remains open for `early`, `fixed relative`, `virtual expression`, `target create`, `matchOverrideMiss`, `limit reset 1`, `limit reset 2`, `limit reset 4`, `limit reset 64`.

### Compatibility checks

On PHP 8.5.6 on macOS ARM64, both modes passed 2,519 supplemental cases with 9,562 assertions. The seven new URL cases account for 73 assertions. Reversing the nonempty-scheme check in an isolated build caused two failures and one error. The complete HttpFoundation suite kept its 2,425 tests, 4,657 assertions and 14 inventoried skips. All 8,825 protected paths matched the pinned revision.

The URL guard added 12 CLI comparisons with OPcache off and on and six requests in a single FPM worker per backend. Each Composer mode covered 937 isolated CLI cases, four kernel runs, 628 FPM requests and four additional requests without a finish function per backend. A separate local comparison used seed 575145 and 6,000 paths with four stack variants and two methods. All 48,000 results, exceptions, PCRE status values and callback traces agreed across the pinned source, PHP fallback and release extension with OPcache on and off. The separator scan matched a sliding window on every string up to nine bytes drawn from colon, slash, `a`, NUL and 0xff (2,441,406 inputs).

### URL timings

The local comparison alternated 13 groups of three fresh PHP 8.5.6 CLI processes with OPcache enabled. Each process checked the results, warmed each case with 100 calls and measured 125,000 operations. Times are medians in nanoseconds per call. The middle column uses the previous native implementation at `031485c2ab`. The last three rows are extra probes for a relative network path, a fully qualified HTTPS URL and a mailto URI. The strict comparison below uses the unchanged repository workloads.

| Case | Pinned PHP | Previous Rust | Current Rust | Faster than PHP |
| --- | ---: | ---: | ---: | ---: |
| early | 61.8 | 66.5 | 61.3 | 11/13 |
| absolute | 1679.0 | 651.2 | 530.1 | 13/13 |
| sibling | 1940.8 | 1040.6 | 963.1 | 13/13 |
| fragment | 2010.1 | 915.1 | 761.1 | 13/13 |
| relative | 435.8 | 244.3 | 232.8 | 13/13 |
| context | 347.0 | 312.6 | 295.6 | 13/13 |
| context fragment | 373.6 | 326.6 | 310.0 | 13/13 |
| fixed root | 167.8 | 255.6 | 141.9 | 13/13 |
| fixed sibling | 234.6 | 317.3 | 230.8 | 11/13 |
| fixed fragment | 334.4 | 412.8 | 258.8 | 13/13 |
| fixed relative | 108.7 | 194.3 | 106.2 | 13/13 |
| network | 56.6 | 56.6 | 53.3 | 13/13 |
| absolute input | 53.2 | 58.6 | 62.7 | 0/13 |
| scheme | 95.8 | 100.1 | 73.6 | 13/13 |

The focused comparison still had higher or equal medians for `absolute input`. The strict seven-round comparison at 10,000 calls per case recorded lower medians for 103 of 120 scenarios. The following cases keep the performance gate open.

`stack empty`, `one attribute`, `alternating paths`, `virtual attribute`, `virtual expression`, `target create`, `stackMain0`, `stackMain1`, `stackMain2`, `stackMain32`, `popEmpty`, `stackCreateEmpty`, `limit reset 2`, `limit reset 64`, `map 1`, `virtual 1`, `virtual 2`.

## Targeted cache control

The Rust extension reads simple `CDN-Cache-Control` style fields directly into a Zend array. PHP joins the field lines in order. Rust folds directive names to lowercase, retains Zend’s numeric key conversion and lets later occurrences replace earlier values. The response bag still supplies live lines on every read. Only the last normalized field name, at most 256 bytes, can be reused for a direct lookup on an exact `ResponseHeaderBag`. No response, header value or parsed directive array survives a call in the extension.

The common parser accepts printable ASCII fields up to 8,192 bytes with a single optional equals sign and either a bare value or a complete quoted value. The original scanner handles escapes, mixed quoting, repeated equals, control bytes and longer input. Rust can group the PCRE captures in one pass for `,=`. Other separator layouts keep their original grouping path. The guarded parser and renderer require a PHP 8.5 build with the PCRE headers, default match and recursion limits, a clean last error and no active execution observer. Nonstandard settings and namespace overrides keep the PHP calls that determine their behavior.

`HeaderUtils::combine()` accepts packed scalar rows on the direct path. `HeaderUtils::toString()` uses the direct renderer for dense string keys with flags and supported string values. It escapes backslashes and double quotes. The token alphabet for values excludes `+`, so `x="a+b"` stays quoted. Numeric keys, references, sparse arrays, objects and custom join behavior retain the corresponding Zend or PHP operations.

Rust applies updates to a copy of the directive map. PHP keeps the live bag, key sorting and virtual writes. Switching between private and public still issues both writes in order. Special headers such as `Set-Cookie`, `ETag` and `Cache-Control` keep their cookie or freshness handling.

The 15 new cases pass with 345 assertions on the pinned sources, the PHP fallback and the native extension. The four upstream test classes and four boundary suites run 251 cases with 814 assertions per backend. The tests cover the full byte range in rendered values, duplicate keys, multiple lines, empty values, numeric names, callback order, copy-on-write, object release, PCRE errors and namespace overrides.

Local comparisons against the pinned component matched 60,000 reads at three PCRE limits. Splitting, combining and rendering all 111,111 strings of length zero through five over ten representative bytes gave the same results and PCRE status across the three implementations with CLI OPcache off and on. A separate three-way check matched 16,384 read and write sequences with CLI OPcache off, with it on, and over 64 requests in a single FPM worker per backend. The worker check verified release of bags and cache objects 128 times. The override probe matched 179,200 calls in order per backend in each CLI mode, including an override returning a stringable object.

The new cases reject eight independent native changes to quote contents, repeated equals, escaping, lowercasing, removal, special headers, PCRE limits and the plus sign. They also reject a PHP change that skips the namespace override of `implode`. The private build without the PCRE cache bridge passes the same 15 tests.

### Cache target names

The constructor calls PHP’s unqualified `preg_match()` the first time so PHP binds the function in the correct namespace. Later calls can use a Rust lookup table for nonempty HTTP tokens up to 8,192 bytes. Zend appends `-Cache-Control` to the original bytes. A plus sign is legal in a target name. Invalid input goes through the PHP expression and exception path. The same fallback handles longer input, nonstandard PCRE limits, pending PCRE errors, execution observers, overridden functions and an older extension without the helper. No field value or bag is cached.

The [boundary tests](tests/CacheTargetBoundaryTest.php) check all 256 bytes, exact exception messages, the length boundary, case preservation and PCRE error recovery. All 270 assertions pass with PHP, the preceding extension and the current build. A private build accepting a colon failed both the boundary suite and the [JIT probe](integration/cache-target.php). The probe exercises early and late namespace bindings before and after preloading the class. In each mode a single FPM worker per backend processed 64 requests with 256 targets each. The 16,384 outcomes matched pinned PHP, including the original header spelling, errors and changes in function resolution between requests.

On macOS arm64 with PHP 8.5.6 and CLI OPcache, the following medians use 11 rounds of 95,000 calls after 100 warmups. The process order alternates. The earlier constructor benchmark now exercises the native token check.

| Target | Pinned PHP ns | Previous extension ns | Current extension ns | Faster than PHP |
| --- | ---: | ---: | ---: | ---: |
| `CDN` | 164.7 | 163.5 | 154.4 | 11/11 |
| Alternating `CDN` and `Edge` | 188.2 | 188.0 | 174.8 | 10/11 |
| Mixed punctuation | 171.7 | 170.8 | 159.8 | 11/11 |
| 80 bytes | 209.9 | 211.5 | 187.5 | 11/11 |

The strict five-round component run at 3,000 calls per case recorded 642 lower medians out of 647. The five remaining cases were `early`, `fixed relative`, `alternating paths`, `virtual expression` and `inputInitial`. The performance gate remains open.

### Targeted cache measurements

The extension and the pinned PHP sources run with CLI OPcache on macOS arm64 with PHP 8.5.6. Each process warms 100 calls per case and then checks 10,000 timed calls. The table shows medians across seven process pairs with alternating execution order. The last column counts pairs in which the extension took less time.

The common field contains `max-age=300, public, stale-if-error=75`. The multiple-line case splits it after `public`. The alternating case changes the field name on every call. The quoted read retrieves `a,b` from a separate field. The pair switches to private and back to public, and the removal case sets and removes `no-store`. The varying-age case changes the value on every iteration and verifies the returned string.

| Operation | PHP ns | Extension ns | Extension / PHP | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| `target create` | 165.0 | 164.9 | 1.00 | 4/7 |
| `target empty` | 153.3 | 100.1 | 0.65 | 7/7 |
| `target all` | 2,877.2 | 506.6 | 0.18 | 7/7 |
| `target multiple` | 2,899.4 | 532.5 | 0.18 | 7/7 |
| `target quoted` | 2,235.1 | 467.5 | 0.21 | 7/7 |
| `target get` | 2,894.0 | 535.7 | 0.19 | 7/7 |
| `target has` | 2,886.9 | 517.3 | 0.18 | 7/7 |
| `target alternate` | 2,921.3 | 659.2 | 0.23 | 7/7 |
| `target set` | 3,664.4 | 1,221.6 | 0.33 | 7/7 |
| `target pair` | 15,551.5 | 4,939.4 | 0.32 | 7/7 |
| `target remove` | 7,776.1 | 2,458.8 | 0.32 | 7/7 |
| `target varying age` | 3,869.5 | 1,467.6 | 0.38 | 7/7 |
| `header split` | 2,525.8 | 503.5 | 0.20 | 7/7 |
| `header combine` | 188.3 | 175.9 | 0.93 | 7/7 |
| `header render` | 278.6 | 241.1 | 0.87 | 7/7 |
| `header render quoted` | 341.4 | 216.4 | 0.63 | 7/7 |

The extension ran all 15 changed header and targeted cache operations faster in every process pair in two separate runs. Reading three directives took 2,877.2 ns with PHP and 506.6 ns with the extension. Changing the age and reading it back took 3,869.5 ns with PHP and 1,467.6 ns with the extension. Combining three pairs had the smallest gain, from 188.3 to 175.9 ns.

In the earlier targeted cache run with `--targeted-cache --attribute-sizes`, 53 of 64 scenarios had lower medians. That includes the unchanged PHP constructor, a control with a difference below 0.1%. Excluding that control, 52 of 63 operations had lower medians. The extension led in 20 of the 30 standard cases and 17 of the 18 additional attribute cases. A separate run of the standard benchmark found 19 lower medians. Alternating paths changed direction and the one-rule virtual case led in only two of seven pairs despite a lower median. The strict comparison exits with status 1. HttpFoundation still falls short of the speed requirement.

The extended comparison found no gain for `stack main`, `stack empty`, `early`, `fixed root`, `fixed sibling`, `fixed fragment`, `fixed relative`, `one attribute`, `virtual attribute`, `virtual expression`, `virtual 2`.

## Request rate limiting

`AbstractRequestRateLimiter` still calls every limiter in order, even after a denial. `consume()` spends one token and `peek()` spends zero. Rust compares ordinary `RateLimit` results as they arrive. A denial wins, followed by fewer remaining tokens and then a later retry date. Zend compares the dates. Equal results keep the first object.

The comparison reads the current values after each callback. Subclasses, lazy objects and missing fields go through the PHP getters. PHP collects the latest reset time across all results and creates a replacement only when that time differs from the winner's. The extension checks for `getResetAt()` on the loaded base class once per request. With older dependencies or a custom `method_exists()`, PHP checks each result individually. Individual limiter implementations stay in PHP. The extension now handles [reset traversal](#request-limiter-reset).

The 18 new tests pass with 56 assertions on the pinned sources, the fallback and the extension. They cover ties, object identity, mutations between callbacks, virtual getters, lazy results, reset hooks and exception order. Local checks caught seven deliberate changes to the Rust implementation and four to the PHP bridge in private copies.

A separate comparison used 16,384 sequences of one to eight results per configuration. The pinned implementation, PHP fallback and extension agreed in CLI with OPcache off and on and in a reused FPM worker over 64 requests. The comparison passed with the current `RateLimit` class and with the class from `57d450bcaf` before `getResetAt()` was added. This checks the older class in isolation.

The original `--request-limits` comparison below predates native reset traversal. It uses fixed results to isolate the cost of combining decisions. It excludes storage, network calls and token generation. Each cell gives the median PHP / extension time in nanoseconds per call on macOS arm64 with PHP 8.5.6 and CLI OPcache. Each of seven alternating process pairs checks 100 warmup calls and 10,000 timed calls per scenario against the pinned PHP sources at `42c5c3beed`.

| Limiters | Consume | Peek | Denial | Equal tokens | Reset dates | Overridden getters | PHP reset control |
| ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 1 | 218.6 / 203.1 | 218.4 / 203.0 | 215.8 / 204.3 | 218.6 / 208.7 | 239.9 / 220.4 | 235.5 / 219.9 | 91.7 / 92.8 |
| 2 | 440.1 / 375.7 | 438.5 / 369.5 | 418.4 / 331.8 | 480.2 / 407.7 | 642.9 / 592.1 | 513.0 / 485.0 | 111.1 / 111.3 |
| 4 | 844.1 / 698.8 | 831.3 / 699.3 | 780.3 / 599.0 | 959.0 / 819.6 | 1,068.7 / 932.7 | 1,020.0 / 951.8 | 165.2 / 167.0 |
| 16 | 3,252.8 / 2,622.4 | 3,243.7 / 2,600.2 | 2,933.0 / 2,115.4 | 3,816.0 / 3,184.4 | 3,590.6 / 2,953.4 | 4,056.2 / 3,745.6 | 400.2 / 399.4 |
| 64 | 12,805.7 / 10,269.3 | 12,752.4 / 10,245.3 | 11,508.8 / 8,151.6 | 15,184.8 / 12,606.7 | 13,673.3 / 11,054.3 | 16,024.3 / 15,019.6 | 1,342.1 / 1,336.3 |

All 31 `consume()` and `peek()` cases, including empty input, had lower medians in two runs. The extension was faster in 405 of 434 process pairs. With 64 limiters, the median fell by 19.8% for ordinary results, 29.2% with an initial denial and 6.3% with overridden getters. These measurements cover the selection policy only.

With `--targeted-cache --attribute-sizes --request-limits`, 84 of 100 scenarios had lower medians. Excluding the unchanged constructor and five PHP `reset()` controls, 82 of 94 improved. The strict comparison exits with status 1. HttpFoundation still falls short of its performance target.

The remaining cases without a gain in this run were `stack main`, `stack empty`, `early`, `fixed root`, `fixed sibling`, `fixed fragment`, `fixed relative`, `one attribute`, `virtual attribute`, `virtual expression`, `map 1`, `virtual 2`.

### Request limiter reset

[`AbstractRequestRateLimiter::reset()`](../src/Symfony/Component/HttpFoundation/RateLimiter/AbstractRequestRateLimiter.php) asks the subclass for its limiters once per request argument. During normal startup, a Zend method calls the protected getter on the actual receiver. With preloading, a debug build or late module loading, the [PHP trait](../src/Symfony/Component/HttpFoundation/Internal/RequestLimiterReset.php) supplies the array to the extension. Without the extension it runs the original loop.

[Rust](src/http_foundation/rate_limiter.rs) walks the packed slots or mixed buckets of a by-value snapshot in insertion order. It skips deleted entries and calls repeated receivers each time. From the first reference onward, it copies the next value before releasing the previous loop variable. An earlier callback or destructor can change a later reference. An exception stops traversal immediately. Zend releases the snapshot before the final loop variable.

The [Zend bridge](src/zend_bridge.c) remembers two public callback targets per PHP request and executes the methods even when their bodies are empty. It leaves magic calls, unusual object handlers, visibility checks and argument errors to a callback in the original class scope. No receiver is cached. The helper moves the array out of its argument slot so that an exception trace cannot retain unvisited objects.

[Ten additional cases](tests/RequestLimiterResetTest.php) pass with 35 assertions on the pinned sources, the PHP fallback and the extension. Skipping the first receiver in a private copy broke eight cases. The [JIT probe](integration/limiter-reset.php) checks exception lifetime with trace arguments enabled, then verifies getter and callback counts over 4,096 iterations with and without preload. A separate local comparison matched 26 cases in four CLI configurations, allowing for the new file and line in diagnostics. A PHP 8.5.14 debug build passed 38 focused tests in both preload configurations.

The focused `--request-limits` workloads ran for eleven alternating rounds of 10,000 calls on macOS arm64 with PHP 8.5.6 and CLI OPcache. The extension measured lower medians than pinned PHP in 36 of 36 cases. Reset measurements below are nanoseconds per call. The last column counts rounds faster than pinned PHP.

| Limiters | PHP at `42c5c3beed` | Extension at `cfad322229` | Native reset | Faster rounds |
| ---: | ---: | ---: | ---: | ---: |
| 1 | 93.3 | 92.3 | 76.9 | 11/11 |
| 2 | 111.8 | 111.4 | 88.8 | 10/11 |
| 4 | 164.9 | 164.7 | 109.7 | 11/11 |
| 16 | 413.5 | 405.5 | 247.0 | 11/11 |
| 64 | 1,361.9 | 1,391.0 | 775.1 | 11/11 |

A separate local check counted every callback over eleven rounds of 12,000 calls. With repeated, alternating or mixed receivers, references, string keys and sparse indexes, all 24 medians were lower than PHP. With preloading, seven rounds put all 18 cases of four or more receivers ahead. All six single-receiver cases were slower. One counter increment took 90.7 ns against 83.2 ns in PHP. Keep the preload cost visible when assessing the component.

The [Linux run on `2cd631f651`](https://github.com/taciclei/symfony/actions/runs/50461819405/job/155703234199) measured lower medians for all five reset sizes. One receiver took 47.2 ns against 57.9 ns for pinned PHP. With 64 receivers it took 451.9 ns against 635.8 ns. The complete Linux comparison still had two cases without a gain, `bodyForm` and `bodyScalar`.

## Native request stack methods

During normal extension startup, [RequestStackMethods](../src/Symfony/Component/HttpFoundation/Internal/RequestStackMethods.php) supplies four internal methods to `RequestStack`. Rust selects the main, current or parent request and decides which entry to remove in `pop()`. Zend reads the private array in the declaring class, even when a subclass has its own `requests` property. The public signatures, documentation and ability to override these methods are unchanged. Reflection shows the trait, may list methods in a different order and reports the four native methods as internal without PHP source locations.

With OPcache preloading configured, the PHP trait calls the same Rust helpers. This avoids persisting an internal trait in the preload image. A temporary module loaded with `dl()` also uses the PHP trait. Without the extension the trait uses PHP throughout. The following sections describe earlier revisions and their measurements.

A lookup uses the element count to compute a key. Removal uses insertion order. For shared arrays, Zend separates storage before moving the last object. Copying a mixed array can compact holes, so the bridge finds the last bucket again and Rust checks whether the next append should reuse its numeric key. String keys and the largest signed key do not rewind the next index. The bridge resets the cursor and returns the underlying object for referenced entries. Observers, active iterators, custom `array_pop` implementations and malformed tails take the scoped PHP path. A bad return type still raises a public method error after removal. Lazy objects, magic reads and missing key warnings retain PHP evaluation order.

The tracing JIT exposed a bug in the previous adapters. After warmup, a closure could read a child's public property in place of the parent's private array, including during session selection. Named private methods keep these reads in the correct scope. The [CI check](tools/ci-responses.sh) runs [4,096 iterations](integration/stack-methods-jit.php) with and without preloading for each backend. It verifies the active JIT, session identity, missing key warnings, stack order and child property. The same job preloads RequestStack and the response classes for 985 tests with 2,970 assertions. The PHP job starts in parallel with compilation, and the extension job uses the verified release artifact.

The [eight additional tests](tests/RequestStackMethodsTest.php) make 84 assertions per backend. Deliberately changing request selection and key reuse in a separate build broke three tests. On macOS arm64, 336,000 seeded operations agreed with pinned PHP both with and without tracing JIT. Another 16,384 sequences matched across pinned PHP, current PHP and the extension, including a reused PHP-FPM worker with preloading. The checks include reentrant error handlers, references, sparse keys, cursor position and subclass properties.

### MIME registry access

[Request](../src/Symfony/Component/HttpFoundation/Request.php) initializes the base registry. When `setFormat()` or `getMimeTypes()` runs on the base class, the [Zend bridge](src/zend_bridge.c) checks the active method and static layout before borrowing the current registry. No pointer to a row survives a callback or reset. Subclasses retain their own late static initialization and lookup hooks. Earlier modules still use the existing PHP adapters. With the new PHP checkout and the preceding extension, 38 tests passed in each of four CLI configurations, including preload and tracing JIT.

For an ordinary write Zend separates snapshots and selects a slot using PHP numeric key rules. [Rust](src/http_foundation/request/format/direct.rs) prepares the new row or returns control to PHP for a reference or indirect slot. The bridge preserves the hash collision chain and publishes the row before releasing the old one. A destructor can read the replacement, reset the registry and throw. Reads use the same Rust conversion as the two-argument adapter.

[Four additional tests](tests/RequestMimeRegistryTest.php) exercise colliding keys, numeric limits, snapshots, aliases, late binding and a reentrant destructor. The [JIT probe](integration/mime-registry.php) checks unrelated callers and runs 4,096 iterations per mode. Disabling numeric key conversion in an isolated build failed both checks. The restored build passed 1,666 focused tests with 9,320 assertions per backend before and after preload. Forcing tracing JIT across the entire group passed with the extension. PHP alone reproduced the ServerBag and intermittent HeaderBag property hook failures on pinned sources.

Each of six local CLI modes matched the reference on 16,384 registry sequences with 12 operations each and on 336,000 stack operations. Separate FPM workers matched 16,384 sequences with and without preload. The PHP 8.5.14 debug build passed 171 selected tests per mode. Local Psalm analysis reported the same 12 issues in Request.php as before this change.

The [registration](benchmarks/stack-formats.php) and [negotiation](benchmarks/request-formats.php) workloads ran in 13 alternating rounds of 30,000 operations with PHP 8.5.6 and OPcache on macOS arm64. Across 42 format and content negotiation workloads, the extension recorded 42 lower medians than pinned PHP at ordinary startup and 42 under preload. The tables show the eleven direct registry workloads in median nanoseconds. The last column counts rounds faster than pinned PHP.

#### Registry at ordinary startup

| Case | Pinned PHP | `0a330c239f` | New build | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| `formatWriteString` | 78.11 | 74.75 | 67.94 | 13/13 |
| `formatWriteList` | 67.17 | 64.02 | 59.38 | 13/13 |
| `formatReset` | 62.73 | 41.26 | 44.78 | 13/13 |
| `formatResetChild` | 62.94 | 41.29 | 43.82 | 13/13 |
| `formatCycle` | 194.23 | 167.55 | 175.96 | 12/13 |
| `formatListCycle` | 183.97 | 155.69 | 163.51 | 12/13 |
| `mimeJson` | 77.75 | 59.34 | 59.44 | 13/13 |
| `mimeUnknown` | 64.64 | 54.96 | 54.41 | 11/13 |
| `mimeRegistered` | 79.62 | 58.54 | 58.24 | 13/13 |
| `mimeList` | 72.53 | 67.05 | 62.27 | 12/13 |
| `mimeEmpty` | 55.29 | 50.53 | 45.71 | 13/13 |

#### Registry with OPcache preload

| Case | Pinned PHP | `0a330c239f` | New build | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| `formatWriteString` | 78.04 | 74.91 | 68.25 | 12/13 |
| `formatWriteList` | 67.38 | 63.84 | 58.75 | 12/13 |
| `formatReset` | 62.93 | 41.07 | 41.56 | 13/13 |
| `formatResetChild` | 63.36 | 41.31 | 41.65 | 13/13 |
| `formatCycle` | 194.08 | 167.24 | 169.16 | 11/13 |
| `formatListCycle` | 184.61 | 155.11 | 159.84 | 12/13 |
| `mimeJson` | 77.39 | 59.35 | 59.48 | 13/13 |
| `mimeUnknown` | 63.15 | 54.86 | 54.52 | 12/13 |
| `mimeRegistered` | 75.91 | 59.52 | 58.52 | 13/13 |
| `mimeList` | 70.20 | 67.68 | 61.79 | 12/13 |
| `mimeEmpty` | 55.43 | 51.08 | 45.21 | 13/13 |

In the first comparison, writing a string and resetting the registry together took 176.0 ns at ordinary startup versus 167.5 ns in the previous extension. A separate run of the six registration and reset workloads used 17 rounds of 86,000 operations. It recorded 6 gains over PHP at startup and 6 under preload. The same combined operation took 168.7 ns versus 167.5 ns previously at startup and 168.0 ns versus 171.4 ns previously under preload. Standalone writes and combined operations should be compared separately.

The full macOS comparison measured 718 lower native medians out of 721 in five rounds of 3,000 operations and 717 of 721 in seven rounds of 3,600 operations. The first run showed no gain on `early`, `fixed relative`, `localeClone`. The second run showed no gain on `missing`, `matchOverrideMiss`, `localeClone`, `parameterDefault`. The performance check remains open across platforms.

### Format registration and reset

For the base `Request` class, [Rust](src/http_foundation/request/format/direct.rs) keeps the original keys and references of a MIME list and asks Zend to build a single entry for a string. [The PHP method](../src/Symfony/Component/HttpFoundation/Request.php) initializes the default map and handles writes that need PHP scope. The [direct registry adapter](#mime-registry-access) now handles ordinary writes. This preserves numeric and binary keys, copy on write, typed references and destructor timing. A subclass still uses the original Rust callback path with late static binding so it can override the initializer.

[The reset method](../src/Symfony/Component/HttpFoundation/Internal/RequestStackReset.php) is imported after the other stack methods. This restores the original public method order. The [Zend bridge](src/zend_bridge.c) checks the frame and the protected static property layout, then borrows the live slot. [Rust](src/http_foundation/request_stack.rs) puts null in the slot and moves the previous value back to Zend before any destructor can run. A destructor can rebuild the map or throw. References, autoload, observers, unexpected layouts and older extensions use a cached reflection property on Request. Explicit ownership removed a Psalm assignment error on RequestStack. The scoped analysis still reports 12 existing issues in Request.php. Separate PHP checks matched the reference for typed references and reentrant destructors with and without preload.

Without `opcache.preload`, [a native trait](src/http_foundation/request_stack/reset.rs) supplies this method and PHP does not load the file. It resolves the static property once per request and leaves references to Zend, which checks their types.

[Five additional tests](tests/RequestStackFormatsTest.php) cover the order reported by reflection, named arguments, binary and numeric keys, snapshots, references, separate subclass registries and a reentrant destructor. The [JIT probe](integration/stack-formats.php) checks unrelated callers and 4,096 cycles per mode. A separate local build leaving the old map in place failed two new tests and the JIT probe. The restored build passed 1,658 focused tests with 9,265 assertions per backend before and after preload. Forcing tracing JIT across the entire focused PHPUnit run also passed with the extension. PHP alone reproduced property hook failures in ServerBag and intermittently HeaderBag, both seen on the pinned sources.

The 336,000 CLI stack operations per mode and the reflection comparison now agree in method order as well as signatures. PHP trait documentation still differs in indentation. Internal method metadata still differs during ordinary extension startup. Dedicated FPM workers matched 16,384 sequences per mode combining writes, resets and stack operations. The PHP 8.5.14 debug build passed 144 focused tests and matched 72,000 reads in each mode. Repeated includes also passed all 18 combinations of loader order, OPcache mode and backend, including the previous extension with the new PHP files.

To include the [six format workloads](benchmarks/stack-formats.php), run `python3 rust/tools/benchmark-http-foundation.py --stack-formats` or use `--all`. These local measurements use PHP 8.5.6 on macOS arm64 with OPcache and 13 alternating rounds of 64,000 operations. Each table reports medians in nanoseconds. The last column counts rounds faster than pinned PHP. The focused runs also recorded gains on all six format workloads both at ordinary startup and under preload.

#### Ordinary startup

| Case | Pinned PHP | `cea3fd33a4` | New build | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| `formatWriteString` | 78.69 | 420.66 | 76.24 | 12/13 |
| `formatWriteList` | 69.52 | 407.49 | 65.65 | 13/13 |
| `formatReset` | 63.51 | 65.00 | 41.59 | 13/13 |
| `formatResetChild` | 64.56 | 64.31 | 41.98 | 13/13 |
| `formatCycle` | 197.09 | 613.68 | 170.33 | 13/13 |
| `formatListCycle` | 187.43 | 600.11 | 156.87 | 13/13 |

#### With OPcache preload

| Case | Pinned PHP | `cea3fd33a4` | New build | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| `formatWriteString` | 80.54 | 422.97 | 76.91 | 12/13 |
| `formatWriteList` | 69.23 | 408.41 | 66.40 | 13/13 |
| `formatReset` | 64.26 | 65.05 | 41.70 | 13/13 |
| `formatResetChild` | 64.63 | 65.44 | 41.85 | 13/13 |
| `formatCycle` | 198.41 | 622.89 | 170.47 | 13/13 |
| `formatListCycle` | 187.64 | 606.56 | 159.95 | 13/13 |

The full macOS comparison measured 720 lower native medians out of 721 in five rounds of 3,000 operations and 721 of 721 in seven rounds of 3,600 operations. The first run showed no gain on `missingRequestSession`. All six format cases improved in both runs. The performance check remains open across platforms.

### Preloaded request stack reads and removal

With OPcache preload, temporary loading or a debug build of PHP, the [PHP trait](../src/Symfony/Component/HttpFoundation/Internal/RequestStackMethods.php) can now reach the same [Rust selection and removal code](src/http_foundation/request_stack.rs) as the native trait. Older extensions retain their existing adapters. The [Zend bridge](src/zend_bridge.c) checks the receiver, scope, method name and return type before using a PHP frame. It remembers at most four declared method pointers per request. It never keeps a closure, array, object or return value. The same method list drives registration and lookup. Rust resolves the first nonempty call to `array_pop` using the shared built-in lookup.

The [five added tests](tests/RequestStackPreloadTest.php) cover reflected and first-class callables, overrides, suspension during a missing-key warning, removal through references and receiver lifetime. The [JIT probe](integration/stack-reader.php) also rejects unrelated calls and checks cloned stacks for 4,096 iterations. A separate build that read the current request instead of popping it after warmup failed three of the new tests and the preloaded JIT probe. The restored build passed 1,653 focused tests with 9,246 assertions per backend, with and without preload. In a separate run forcing tracing JIT across PHPUnit, the extension passed both modes. PHP alone reproduced two property hook failures in HeaderBag and ServerBag on the pinned sources and the port.

Local comparisons with pinned PHP covered 336,000 operations per mode, with OPcache off, on, preloaded, running tracing JIT, running tracing JIT with preload, and using a temporary extension. They checked results, exceptions, warnings, array positions, keys and references. Public and protected signatures matched by name. The subsequent [format reset change](#format-registration-and-reset) restored the public method order. Docblock indentation can still differ. The PHP 8.5.14 debug build also matched 72,000 reads in each loading mode. In FPM, 64 requests in the same worker matched 16,384 sequences and 128 garbage collection checks per mode. Six more requests checked binding of namespaced `array_pop` overrides.

The stack comparison measured 18 lower native medians out of 18 at ordinary startup and 16 of 18 under preload. The cases without gains at preload were `inheritedEmpty`, `stack empty`. The table shows medians in nanoseconds for the preloaded runs on macOS arm64 with PHP 8.5.6. Each of 11 alternating rounds used 17,000 iterations of [the inherited and sparse cases](benchmarks/stack-methods.php) and [the two main stack reads](benchmarks/http-foundation.php). The final column counts rounds faster than pinned PHP.

| Case | Pinned PHP | `a2fc335956` | New build | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| `inheritedEmpty` | 40.59 | 253.66 | 40.84 | 6/11 |
| `inheritedPopEmpty` | 40.44 | 286.03 | 40.26 | 5/11 |
| `inheritedCurrent` | 54.66 | 367.46 | 47.66 | 11/11 |
| `inheritedMain` | 51.81 | 355.08 | 46.52 | 11/11 |
| `inheritedParent` | 54.00 | 364.74 | 45.80 | 11/11 |
| `inheritedClone` | 111.91 | 464.52 | 101.38 | 10/11 |
| `inheritedSubrequest` | 166.30 | 1,138.88 | 137.21 | 11/11 |
| `stackRequestSubclass` | 54.96 | 60.29 | 46.97 | 10/11 |
| `stackAliasedEntry` | 56.88 | 59.34 | 47.49 | 11/11 |
| `stackAliasedArray` | 53.11 | 57.52 | 46.20 | 11/11 |
| `stackAliasedPushPop` | 96.38 | 438.09 | 86.96 | 11/11 |
| `stackSparseCurrent` | 52.48 | 57.88 | 42.20 | 11/11 |
| `stackSparseParent` | 57.51 | 59.33 | 49.08 | 10/11 |
| `stackSparseMain` | 54.21 | 57.65 | 46.86 | 10/11 |
| `stackSparseClone` | 116.52 | 103.96 | 101.75 | 11/11 |
| `stackAlternating` | 162.00 | 778.70 | 122.98 | 11/11 |
| `stack main` | 53.01 | 58.76 | 46.72 | 11/11 |
| `stack empty` | 39.35 | 51.49 | 39.37 | 7/11 |

A repeat over 15 rounds of 54,000 operations improved 17 of 18 preloaded medians. The empty inherited main read took 41.54 ns compared with 40.92 ns in pinned PHP. Moving the empty check into the PHP trait still left that case behind and increased the time for a populated inherited main read from 46.3 to 53.2 ns over 11 rounds of 36,000 operations. The extension keeps the empty check in the shared handler.

The full macOS comparison measured 715 lower native medians out of 715 in five rounds of 3,000 operations and 714 of 715 in seven rounds of 3,600 operations. The second run showed no gain on `missingRequestSession`. The performance check remains open until the results hold across platforms.

### Request stack performance

The [16 comparisons](benchmarks/stack-methods.php) use the pinned PHP sources, extension revision `61115b8e44` with its corresponding PHP adapters and this revision. Each column gives median nanoseconds for 11 alternating rounds of 54,000 calls with CLI OPcache on PHP 8.5.6, macOS arm64. The last column counts rounds faster than the pinned PHP implementation.

| Operation | PHP | Previous extension | Extension | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| `inheritedEmpty` | 41.7 | 236.0 | 37.9 | 11/11 |
| `inheritedPopEmpty` | 41.9 | 277.6 | 37.0 | 11/11 |
| `inheritedCurrent` | 56.6 | 369.7 | 40.8 | 11/11 |
| `inheritedMain` | 53.7 | 347.0 | 39.3 | 11/11 |
| `inheritedParent` | 55.9 | 368.6 | 39.6 | 11/11 |
| `inheritedClone` | 114.7 | 462.8 | 88.8 | 11/11 |
| `inheritedSubrequest` | 171.3 | 1156.9 | 124.6 | 11/11 |
| `stackRequestSubclass` | 56.9 | 54.7 | 40.9 | 11/11 |
| `stackAliasedEntry` | 58.8 | 56.1 | 41.1 | 11/11 |
| `stackAliasedArray` | 54.8 | 54.7 | 39.8 | 11/11 |
| `stackAliasedPushPop` | 100.1 | 432.5 | 83.1 | 11/11 |
| `stackSparseCurrent` | 52.9 | 52.6 | 39.2 | 11/11 |
| `stackSparseParent` | 57.6 | 55.7 | 42.1 | 11/11 |
| `stackSparseMain` | 54.1 | 54.3 | 41.0 | 11/11 |
| `stackSparseClone` | 120.4 | 464.0 | 93.8 | 11/11 |
| `stackAlternating` | 167.7 | 763.6 | 100.4 | 11/11 |

The strict run retained all 528 earlier cases and added these 16. Over seven rounds of 10,000 calls the extension had lower medians in 523 of 544 cases, including 38 of 38 stack scenarios. In the longer focused run it beat pinned PHP in 16 cases and the previous extension in 16. Run `python3 rust/tools/benchmark-http-foundation.py --all` for the full check or select `--stack-methods` for the new group.

The performance gate remains open. These cases still had equal or higher extension medians in the full run.

`virtual expression`, `target create`, `inputInitial`, `sessionAbsent`, `sessionPresent`, `sessionLazy`, `sessionGet`, `factoryRequest`, `missingRequestSession`, `policyHasMaxAge`, `policyNoDirective`, `policyRevalidate`, `localePreserved`, `routeFormatCached`, `parameterValue`, `parameterDefault`, `parameterNull`, `parameterReference`, `serverValue`, `serverPresent`, `inputMap`.

### Empty stacks and repeated includes

On Linux at `1518d07874`, 35 of the 38 stack scenarios had lower medians. Main request reads on an empty stack still took 0.1 to 0.6 ns longer than pinned PHP in three scenarios. The bridge now returns its initialized null result as soon as the validated private array is empty. Lazy and uninitialized properties still take the scoped path. For nonempty arrays both adapters call the same Rust lookup. Its warning flag distinguishes a missing main key from an entry containing `false`. This removes the second native dispatcher and its extra call to inspect packed storage.

When the extension supplies a method trait, normal startup skips the corresponding PHP file. Without the extension each class loads its PHP file once. Both PHP trait declarations are conditional because OPcache can bind a top-level declaration before an early return. A loader that included the same fallback twice previously caused a fatal redeclaration in four of twelve combinations of backend, load order and OPcache state. All twelve now pass, including temporary modules loaded with `dl()`. [CI exercises duplicate includes](integration/http-foundation-traits.php) and checks which implementation supplied each trait. Across eight classes, all 109 public and protected method signatures matched the pinned sources. Method order and the indentation of reflected PHP documentation can differ.

On macOS arm64 with PHP 8.5.6 and CLI OPcache, a focused comparison covered 66 cases including all 38 stack scenarios. Over 11 alternating rounds of 24,000 calls the extension had lower medians in 65 cases, including 38 stack scenarios. The local strict check still flagged `virtual expression`.

| Empty stack | PHP (ns) | Extension (ns) | Faster rounds |
| --- | ---: | ---: | ---: |
| `stack empty` | 40.6 | 33.6 | 11/11 |
| `stackMain0` | 42.0 | 34.8 | 11/11 |
| `inheritedEmpty` | 41.7 | 34.6 | 11/11 |
| `popEmpty` | 41.9 | 34.6 | 11/11 |

In a second comparison of 36 stack cases over 11 rounds of 80,000 calls, 36 medians beat pinned PHP and 30 beat the preceding extension. Run `python3 rust/tools/benchmark-http-foundation.py --request-stack --request-stack-lifecycle --stack-methods --rounds 11 --iterations 24000` for the first comparison. The full suite still covers 544 cases.

## Request stack reads

On an exact `RequestStack`, Rust selects the current and parent request without creating closures or calling PHP twice for every read. The index is the element count minus one or two. Empty and invalid offsets are checked before indexing. A dense packed array can be borrowed as a slice until Zend copies the selected value. For mixed or sparse arrays Rust asks Zend for the signed key, including a possible parent at `-1`. No pointer or request survives the call in native storage.

PHP performs the property read and enforces the public return type. Subclasses keep the two scoped callbacks because a magic property read can change the next value or release a temporary. The construction and removal section below describes the subsequent change to main request reads.

The lookup and head helpers use ordinary Zend frames. Zend dereferences the copied result and masks the input array in exception traces, including warnings promoted to exceptions.

Five additional cases with 22 assertions cover negative keys, holes, references, array position, lazy initialization and return type errors. Swapping the two offsets in the candidate failed all five, three earlier boundary cases and three original tests. A separate seeded comparison performed 72,000 reads on 24,000 stacks per backend with CLI OPcache off and on. Request identities, warnings, exceptions and array positions agreed across the pinned source, PHP fallback and release extension.

On PHP 8.5.6 on macOS ARM64, both backends passed 288 EventDispatcher tests with 636 assertions and 2,502 supplemental tests with 9,435 assertions. The unchanged HttpFoundation suite matched on 2,425 tests, 4,657 assertions and 14 optional skips. DI and HttpKernel matched on 2,247 and 2,806 cases respectively. Normal and authoritative Composer autoload matched for 913 isolated CLI cases, four kernel CLI cases and 616 FPM requests plus four fallback requests per backend. The test integrity check covered 8,825 files.

### Request stack measurements

The table gives median nanoseconds per public call in 15 fresh process groups of 350,000 operations with CLI OPcache. Each group alternated the order of the pinned PHP source, the release extension from `0a03c2a6c2` and the new release. Each read checks the identity of the returned object or null.

| Read | Depth | Pinned PHP | Previous extension | New extension |
| --- | --- | --- | --- | --- |
| Current | 0 | 49.5 | 347.1 | 49.1 |
| Parent | 0 | 49.5 | 347.7 | 49.4 |
| Main | 0 | 40.6 | 49.5 | 46.5 |
| Current | 1 | 54.1 | 349.7 | 52.3 |
| Parent | 1 | 51.0 | 345.8 | 50.3 |
| Main | 1 | 52.2 | 77.0 | 60.4 |
| Current | 2 | 54.8 | 348.0 | 52.5 |
| Parent | 2 | 54.9 | 349.1 | 52.5 |
| Main | 2 | 52.4 | 77.0 | 60.5 |
| Current | 32 | 54.7 | 348.6 | 52.3 |
| Parent | 32 | 54.3 | 349.0 | 52.5 |
| Main | 32 | 52.1 | 77.7 | 60.5 |

The current and parent medians improved at all four depths. The extension led PHP in 109 of 120 paired measurements of those reads and 98 of 104 in a separate run. The empty parent difference is below one nanosecond. All four main request measurements improved over the previous extension and remain slower than PHP. Removing the empty guard improved nonempty reads but regressed the empty case. This revision retained the guard.

The seven-round comparison with 10,000 operations per case found 91 lower medians across 112 scenarios and 7 across the 12 additional stack scenarios. Empty current reads changed direction in this shorter run at 49.9 ns with the extension and 48.0 ns with PHP. All four main request scenarios remained slower. The strict comparison exits with status 1. HttpFoundation still falls short of its performance target.

## Request stack construction and removal

A new ordinary stack can share its constructor argument until the first write. Rust checks the keys, next index, internal cursor and every element before allowing Zend to share a dense array of plain `Request` objects. For subclasses, references, custom keys and inputs that might fail partway through construction, the existing traversal calls the typed virtual `push()` in order. Calling the constructor again preserves any existing entries and the next append index.

For `pop()`, the bridge checks the private field layout and rejects lazy or hooked access. Rust selects the last used slot and decides whether to rewind the next index. Zend separates shared arrays before moving the last object, then resets the cursor. Active iterators, nonstandard storage and observers retain the scoped PHP operation. A nonempty stack without key zero raises the usual PHP warning after the Rust borrow ends. An error handler can replace the array or throw.

PHP resolves an unqualified `array_pop()` when execution first reaches the call. Empty removals leave this decision open. Rust stores only the resolution decision in a thread-local cell and clears it at request startup. Six cases alternate early and late definitions, empty calls, shared and sparse storage, and recovery in one FPM worker. The same cases run with CLI OPcache off and on. They caught a prototype which incorrectly began calling an override defined after the first removal.

Ten supplemental tests add 54 assertions. A deliberate change to the rewind condition broke the repeated nested request test. A separate seeded comparison checked 72,000 reads and 96,000 pushes and removals, including aliasing, invalid values, sparse keys, cursor position and warnings. The original source, PHP fallback and extension produced identical results with CLI OPcache off and on.

Both backends pass 2,425 HttpFoundation cases with 4,657 assertions and 14 inventoried skips on macOS ARM64. They also agree on 2,512 supplemental tests with 9,489 assertions. With each Composer loading mode, each backend completed 925 isolated CLI scenarios, four kernel runs, 622 requests in one FPM worker and four requests in a separate fallback pool.

### Construction and removal measurements

The table gives median times in nanoseconds on macOS ARM64 with PHP 8.5.6, CLI OPcache and a release build. Each of 13 rounds ran the pinned PHP sources, the previous extension at `fa54dd332c` and this revision in separate processes, reversing the order on alternate rounds. Each process warmed 100 calls per case and measured 210,000 lifecycle operations or 420,000 individual reads. The last column counts pairs in which this revision beat the pinned PHP source.

| Operation | PHP | Previous extension | This revision | Faster pairs |
| --- | ---: | ---: | ---: | ---: |
| Pop an empty stack | 39.3 | 229.0 | 48.9 | 0/13 |
| Push and pop, initial depth 0 | 94.1 | 373.5 | 87.2 | 13/13 |
| Push and pop, initial depth 1 | 94.3 | 373.4 | 87.2 | 13/13 |
| Push and pop, initial depth 32 | 94.1 | 375.1 | 87.2 | 13/13 |
| Main and nested requests with reads and removal | 270.8 | 874.2 | 241.5 | 13/13 |
| Clone and pop | 104.9 | 392.5 | 93.2 | 13/13 |
| Construct with two requests and pop | 208.6 | 840.4 | 147.6 | 13/13 |
| Construct empty and pop | 75.7 | 400.9 | 80.5 | 0/13 |
| Read main request, depth 0 | 39.3 | 45.9 | 46.3 | 0/13 |
| Read main request, depth 1 | 51.0 | 58.7 | 50.9 | 8/13 |
| Read main request, depth 2 | 50.9 | 58.6 | 50.9 | 9/13 |
| Read main request, depth 32 | 50.6 | 58.9 | 50.8 | 3/13 |

Six of the eight lifecycle operations were faster than PHP in all 13 rounds. Nonempty main reads were within 0.3 ns of PHP. Reading the main request from an empty stack and both empty removal cases remained slower. A separate prototype checked for an empty stack in PHP before entering the extension. It still lost to PHP on empty removal and raised the median nested cycle from 254.9 to 274.1 ns in seven rounds. This revision keeps the empty check in the native operation.

The seven-round run at 10,000 iterations per case found lower medians for 102 of 120 scenarios, including 6 of 8 stack lifecycle cases and 9 of 12 stack reads. The strict comparison exits with status 1. HttpFoundation still falls short of its performance target.

## Replacement sequence

| Slice | Scope | Compatibility checks |
| --- | --- | --- |
| HF-01 | ParameterBag lookup, conversion and filtering, implemented at the boundary above | Missing versus null, numeric/binary keys, virtual calls, enums, property hooks, recursive/shared references, filter flags/callbacks and exact exceptions |
| HF-02 | InputBag, implemented at the boundary above | Scalar restrictions, partial writes, reset/destructor order, raw lookup, explicit array flags and request input semantics |
| HF-03 | HeaderBag, ResponseHeaderBag and HeaderUtils implemented at the boundaries above | Case normalization, repeated values, cookies, cache-control parsing, dates and insertion order |
| HF-04 | ServerBag, FileBag and Request policy slices implemented at the documented PHP/Zend boundaries; Response follows | Globals, duplication, lazy body parsing, uploads, methods, URI normalization and trusted hosts/proxies |
| HF-05 | Response, cookies, redirects, binary and streamed responses | Status/header/body parity, conditional requests, ranges, file lifecycle and CLI/FPM streaming |
| HF-06 | RequestStack, IP helpers, AttributeBag, flash bags, SessionBagProxy, Session, MetadataBag, SessionUtils and NativeSessionStorage activation, regeneration, bag load/save and configuration policy, plus AbstractProxy and SessionHandlerProxy policy implemented; mock/bridge storages, storage factory policy and common session handler policies implemented; native file sessions, handler factory, Redis, Memcached and PDO connection, transaction, schema/DDL, lock acquisition, statement preparation, read/write/retry and remaining mutation policy implemented; MongoDB option, expiry, document, operation and cursor policy implemented; request matcher chain, membership, port, header/query/IP runtime policy, list normalization, GET/HEAD expansion, pattern framing, attribute traversal and expression context implemented. URI signing and verification, URL resolution and common request authority assembly implemented. Targeted cache directives and ordinary field operations implemented. Rust selects the strictest request rate limit. Performance validation remains open | PHP session callbacks, storage handlers, reset/destruction, IP checks and complete component integration |

Run the complete original component suite for each slice, with new boundary tests kept separately.
Keep Zend filtering and PCRE semantics where applications rely on them; Rust types must not silently restrict PHP values or byte strings.
Measure only after semantic parity is established, using Composer and OPcache in both backends.

## Uncommon inputs

Several public calls refused the native path late, or used it for nothing. The cheap test now comes first:

- `HeaderBag` only tries the native Cache-Control change for a response, the only bag that supports it.
- `FileBag` looks at the first upload before asking Rust to read all of them. It checks it inside the loop: the function JIT of PHP never leaves a `foreach` whose body is only a `break`.
- An empty list given to `HeaderUtils::toString()` never reaches Rust.
- `UriSigner` only builds its callbacks for a clock, an expiration object or a function of the namespace. The first signature of a request no longer pays for them.
- `Response::isCacheable()` answers for an uncacheable status before reading the headers. The call still takes 1,612 instructions, against 1,801 before and 1,423 in PHP.
- `setEtag()` leaves the other headers in place when the current Cache-Control line is already the default one.
- `ServerBag` decodes Basic credentials like `base64_decode()` in its lenient mode, so an invalid text no longer repeats the extraction in PHP.
- A parameter that is an object is named from its class, without a call.

Instructions per call on macOS with PHP 8.5, against the original PHP and the previous extension:

| Call | PHP | Before | Now |
| --- | ---: | ---: | ---: |
| Object in a bag with a hook | 8,301 | 9,199 | 7,355 |
| Default entity tag | 10,733 | 11,583 | 8,591 |
| Invalid Basic credentials | 4,590 | 7,241 | 3,266 |
| Empty `toString()` | 1,298 | 2,983 | 1,344 |
| Signature of a reserved parameter | 14,086 | 33,397 | 17,621 |
| Invalid upload | 9,861 | 11,088 | 10,283 |

Parameter bags with a hook that hold no error keep their previous cost. The section below replaces the cost of the subclasses and of the reserved parameters.

## Subclasses of the HTTP classes

The native readers used to accept only the exact class. A child of `Request`, `HeaderBag` or `ResponseHeaderBag` paid for the refusal, then for the PHP code.

`inherited.rs` now looks once per class and per request at what a child overrides. A child that redeclares no property and overrides no replaced method keeps the native path. The answer depends on the use: a child that only overrides `set()` keeps the readers, and a child that only overrides `get()` keeps the writers. An overridden method that is in no list refuses everything. The table is emptied at the end of each request, because Zend can then give the address of a class to another one. Four slots per use in the bridge remember the last refused classes. The table holds 128 classes. Beyond that, a class can be looked at again.

`ksort()` leaves a reference in the cache directives when PHP writes them. A removal reads through it, so a child that only overrides `set()` still removes its other headers natively.

A child that overrides a method still goes through PHP. The functions that dispatch the virtual call now use a plain frame and find the method in its class directly. Each overridden method runs once, in the same order and with the same arguments.

`UriSigner` checks the reserved parameters before the direct signature and before it builds its callbacks.

Instructions per call on macOS with PHP 8.5, against the original PHP and the previous extension:

| Call | PHP | Before | Now |
| --- | ---: | ---: | ---: |
| `get()`, child of `HeaderBag` without override | 2,553 | 4,890 | 2,115 |
| Construction of the same child | 3,197 | 6,127 | 2,447 |
| `set('ETag')`, child of `ResponseHeaderBag` | 6,038 | 6,769 | 3,358 |
| Construction of the same child | 12,004 | 17,013 | 6,218 |
| `getClientIp()`, child of `Request` | 3,472 | 3,965 | 2,200 |
| `getSchemeAndHttpHost()` | 19,070 | 21,890 | 3,367 |
| `getUri()` | 31,900 | 32,012 | 11,066 |
| `getContent()` | 1,562 | 2,123 | 1,342 |
| `get()`, child that overrides `all()` | 2,875 | 5,056 | 4,060 |
| `has()`, same child | 2,599 | 4,311 | 3,771 |
| `isMethodSafe()`, child that overrides `getMethod()` | 1,863 | 4,465 | 2,594 |
| `isMethod()`, same child | 1,862 | 4,755 | 2,257 |
| `getUriForPath()`, child that overrides `getHost()` | 21,083 | 26,484 | 25,162 |
| `sign()` with a reserved parameter, after a first signature | 8,980 | 15,029 | 9,050 |

A child that overrides a reader stays slower than PHP, but costs less than before. The virtual call needs the PHP method, the native function and the overridden method, where PHP needs two of the three.

## Without the extension

The traits of this component come from the extension. Without it, PHP used to load one file per trait and to look for the extension in each method. [One file](../src/Symfony/Component/HttpFoundation/Internal/PhpMethods.php) now declares them all, with the original code of Symfony. `getMethod()`, `getContent()` and the lists of accepted values still call a private method of `Request`, because their functions can be replaced in the namespace of the component. As before, `getHost()`, `isSecure()` and `getRealMethod()` ignore functions replaced in this namespace. EventDispatcher does the same. The previous files remain for an extension that does not register all its traits, for example an older one or with OPcache preload. [These tests](tests/InternalTraitFilesTest.php) cover both cases.

Instructions in thousands, PHP 8.5 with OPcache, macOS arm64:

| Without the extension | Original Symfony | Before | Now |
| --- | ---: | ---: | ---: |
| `Kernel::boot()` | 573 | 602 | 585 |
| Two requests that give a 404 | 4,599 | 4,620 | 4,605 |
| `EventDispatcher::dispatch()`, one listener | 3.09 | 3.81 | 3.15 |
| `Request::getPreferredFormat()`, already read | 1.52 | 1.82 | 1.53 |
| `Request::getMethod()`, already read | 1.36 | 1.54 | 1.54 |

The rest of the boot is the additional file, 5,000 instructions, and the larger classes. With the extension, the boot takes 562, and took 563 before.

## CI findings

On InputBag revision `6a10dd2b64`, the [pull-request native workflow](https://github.com/taciclei/symfony/actions/runs/48152129229) passed Rust quality, complete component and integration comparisons, and normal/authoritative CLI/FPM checks.
The Linux HttpFoundation comparison reported 2,425 cases, 4,662 assertions and 13 exact optional skips per backend, including the newly supplied MongoDB service.
The [push native workflow](https://github.com/taciclei/symfony/actions/runs/48152119772) failed seven RedisArray session assertions in the PHP baseline before loading Rust.
The runner previously selected client ports up to 49999; RedisArray 6.3.0 narrows the parsed port to a signed short.
This revision constrains the client port to its positive range and probes RedisArray explicitly before the suite.
Both high and low ports worked in a local macOS probe, so confirmation of the Linux environment correction remains a separate CI result.
No test or skip inventory changed.
PHPStan, Psalm, upstream integration, PHP 8.4 high/low-dependency, PHP 8.5 through 8.7 and both Windows jobs passed on that revision.
Fabbot still requests punctuation in the frozen lifecycle fixture; it remains unchanged.
Both native workflows on header revision `1441bb5dff` passed: [push](https://github.com/taciclei/symfony/actions/runs/48154967284) and [pull request](https://github.com/taciclei/symfony/actions/runs/48154981585).
This validates the Redis runner correction on Linux along with the complete component, integration and lifecycle gates.
PHPStan, Psalm, upstream integrations and both Windows jobs also passed; only the frozen fixture punctuation finding remains.
During the next slice, cargo-deny rejected the withdrawn Serde 1.0.229 packages.
The lock now selects serde, serde_core and serde_derive 1.0.230 without advisory exclusions or weakened checks.
Cargo also selected the existing Syn 2 version for bindgen's declared >=2,<4 constraint.
On server/file revision `80767f4344`, construction revision `abc23e5da2`, URI revision `6f24ca27f2`, body revision `306a7e58b7`, method/publication revision `afc83d3fa9`, network/trust revision `69230e2fd6`, path revision `be6fad89cc`, negotiation revision `afb365fcf1`, state/rendering revision `5c43708cdf9`, Response revision `c2cf7b3432`, cache revision `d07788d15a`, transport revision `0f69d90b1f`, JSON/redirect revision `4508b225ca`, streamed revision `8e13dbfd16`, SSE revision `a13b226e43`, binary-file revision `7001867ff0`, Cookie revision `d8870cce57`, HeaderUtils revision `241c89df31` and AcceptHeaderItem revision `3c38850730`, GitHub returned no Actions runs for the commits although repository Actions and workflows were enabled. The preceding AcceptHeader revision `55219961a5` also has no Actions run when checked during the File slice. File revision `e7181ea024` has no Actions run when checked during the UploadedFile slice. UploadedFile revision `91a3389b0a` likewise has no Actions run when checked during the IpUtils slice. IpUtils revision `934f668305` has no Actions run when checked during the RequestStack slice.
Only queued external check suites were visible; this is not recorded as a passing remote CI result.
RequestStack revision `bf2af9f293` has no Actions run when checked during the AttributeBag slice.
AttributeBag revision `aa10427914` has no Actions run at publication and when starting the flash-bag slice.
Flash-bag revision `e58468d784` has no Actions run at publication and when starting the SessionBagProxy slice.
SessionBagProxy revision `223c01bf2d` has no Actions run when starting the Session slice.
Session revision `b49cee000d` has no Actions run when starting the MetadataBag slice.
The complete local gates passed on those revisions, and component work continues without waiting for remote scheduling.

MetadataBag revision `7202018841` has no Actions run when starting the SessionUtils slice.

SessionUtils revision `a88eefeef8` has no Actions run when starting the NativeSessionStorage lifecycle slice.

NativeSessionStorage activation revision `4a93ae794d` has no Actions run when checked during the bag load/save slice. Development continues using the local gates without waiting for remote scheduling.

Session bag storage revision `ca96cc10bb` has no Actions run when checked during the storage-configuration slice. Development continues using local gates without waiting for remote scheduling.

Configuration revision `e1451b88c6` has no Actions run when checked during the reference-lifetime follow-up.

Session option reference revision `21fd27786e` has no Actions run when checked during the storage proxy slice. Local gates remain the evidence for this slice until remote jobs are scheduled.

Session storage proxy revision `bebe4791bb` has no Actions run when checked during the mock storage, PHP bridge and factory slice. Local validation continues without waiting for remote scheduling.

Mock/bridge storage revision `673416f439` has no Actions run when checked during the common session handler slice. Local validation continues without waiting for remote scheduling.

Common session handler revision `db076b1d0f` has no Actions run when checked during the native file session and handler factory slice. Local validation continues without waiting for remote scheduling.

Native file/factory revision `6f59bd9137` has no Actions run when checked during the Redis handler slice. Local validation continues without waiting for remote scheduling.

Redis handler revision `c0449aa7d5` has no Actions run when checked during the Memcached handler slice. Local validation continues without waiting for remote scheduling.

Memcached handler revision `7aff061b89` has no Actions run when checked during the PDO connection slice. Local validation continues without waiting for remote scheduling.

PDO connection revision `8cf2bec587` has no Actions run when checked during the transaction slice. Local validation continues without waiting for remote scheduling.

PDO transaction revision `e8254271ec` has no Actions run when checked during the schema slice. Local validation continues without waiting for remote scheduling.

PDO schema revision `3ce511113e` has no Actions run when checked during the lock slice. Local validation continues without waiting for remote scheduling.

PDO lock revision `450672566e` has no Actions run when checked during the statement slice. Local validation continues without waiting for remote scheduling.

PDO statement revision `5697ac0717` has no Actions run when checked during the read/write slice. Local validation continues without waiting for remote scheduling.

PDO read/write revision `1a14512dfd` has no Actions run when checked during the mutation slice. Local validation continues without waiting for remote scheduling.

PDO mutation revision `1800ee093e` has no Actions run when checked during the MongoDB environment step. Local validation continues without waiting for remote scheduling.

MongoDB environment revision `41f557e528` has no Actions run when checked during the native handler slice. Local validation continues without waiting for remote scheduling.

MongoDB policy revision `21febfe6a4` has no Actions run when checked during the request matcher runtime slice. Local validation continues without waiting for remote scheduling.

Request matcher runtime revision `8237568146` has no Actions run when checked during list normalization. Local validation continues without waiting for remote scheduling.

Request matcher list revision `f45798fe19` has no Actions run when checked during pattern matching. Local validation continues without waiting for remote scheduling.

Request matcher pattern revision `bbf804e888` has no Actions run when checked during URI signing. Local validation continues without waiting for remote scheduling.

URI signer revision `0387da1131` had no Actions run when checked during URL resolution work. The results here are local.

The URI digest revision `ab40dbce57` had no Actions run, check run or status during matcher optimization. The results here are local.

Matcher optimization revision `78dc64f0e6` had no Actions run, check run or status during the URL follow-up. The results here are local.

GitHub returned no Actions run, check run or status for the URL optimization revision `3f96095bac` during the attribute work. The results here are local.

GitHub returned no Actions run, check run or status for the previous matcher revision `bad06da477` during the short rule and expression work. The results here are local.

GitHub returned no Actions run, check run or status for the preceding revision `85a9c3fd1b` during the PCRE cache work. The measurements and validation here are local.
