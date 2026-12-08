# HttpFoundation native slices

EventDispatcher passed both Linux workflows on `32f943b15a`, including complete DI/HttpKernel comparisons and normal/authoritative CLI/FPM lifecycle checks.
ParameterBag and InputBag now delegate lookup, conversion policy and filtering to Rust.
InputBag also delegates input validation, bulk traversal and replacement sequencing.
The rest of HttpFoundation remains PHP; this is not completion of the component.

## ParameterBag boundary

| Surface | Rust responsibility | Retained PHP or Zend boundary |
| --- | --- | --- |
| all, get, has, keys | Missing/null selection, array validation, key enumeration and string key conversion | Scoped property reads, coalescing access to uninitialized properties and exception formatting |
| getString, getAlpha, getAlnum, getDigits | Virtual lookup, scalar/Stringable validation and conversion selection | Zend string conversion and the original PCRE expressions |
| getInt, getBoolean, filterCallback | Virtual filter dispatch, null rejection and callback option construction | Existing PHP signatures, scalar return checks and exception classes/messages |
| filter and nested array traversal | Option normalization, flag policy, callback validation, invalid-result handling, iterative traversal and active-reference cycle detection | Zend filter_var, bitwise coercions, typed-reference assignment and exception formatting |
| getEnum | Uses native get through the existing virtual method | The original typed return inside try/catch, enum factory invocation and previous-exception chain |
| Constructor, writes, count, iterator | No additional policy to port in this slice | Direct typed property operations, array_replace, count and the anonymous ArrayIterator subclass |

Policy, validation decisions and traversal belong in Rust whenever PHP behavior can be preserved.
Retained PHP must have a specific engine or extension-point purpose; the original fallback remains available for reference comparisons.
Moving getEnum's typed return to a closure changes both the caught exception and the method name in its message when a factory returns an invalid object.
A separate boundary case records why that small engine boundary remains PHP.

Rust reads the parameter property twice when get finds a key, matching the original conditional expression and observable property hooks.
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
| set | Scalar/array/Stringable acceptance before publication | Direct property-offset assignment, preserving typed references and destructor reentry |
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

## Reference environment

The integration runtime locks PHPUnit 13.3.6 with `~13.3.0`.
It supports the exception assertion methods used by the unchanged HttpKernel tests without the abstract-class Group deprecation introduced by later PHPUnit releases.
No test, attribute, PHPUnit configuration or deprecation setting was changed to hide a diagnostic.
DBAL 4.6.0 and Predis 2.4.1 remain the original PHP dependencies added during reference preparation.

The runner starts a private single-node Redis cluster with all slots assigned, loopback ports, a temporary directory and persistence disabled.
Redis, RedisArray, RedisCluster, Predis and Predis cluster session cases run against that instance.
The server is stopped on both successful and exceptional exits; existing Redis services and global PHP configuration are untouched.
Native subprocesses inherit the extension through temporary INI files.

```sh
composer install --working-dir=rust/integration-runtime --no-interaction
python3 rust/tools/test-http-foundation.py --extension rust/target/release/libsymfony_rust.so
```

Use `.dylib` on macOS and `--php` for a specific binary.
Install matching PHP development headers, the Redis PHP extension, redis-server 7 or newer and redis-cli.
An isolated Redis module can be loaded with `--redis-extension /absolute/path/to/redis.so` without editing php.ini.
The runner also requires curl, fileinfo, pdo_sqlite, session and sockets.
CI installs Redis 6.3.0, igbinary, memcached and mongodb PHP extensions.
A MongoDB 8.0 service is pinned by image digest, waits for a health check and provides its assigned loopback port through MONGODB_URI.
A local run with the mongodb extension must likewise supply a dedicated MongoDB test service through MONGODB_URI.
The MongoDB fixtures write to their fixed test database and collection; use an isolated service.

## Verification

The complete original HttpFoundation XML suite reports 2,420 tests and 4,582 assertions in each backend on macOS ARM64 with PHP 8.5.6, PHPUnit 13.3.6 and Redis 6.3.0.
Forty optional cases are skipped locally: 14 Memcached, 12 MongoDB, 11 Relay, one igbinary, one FrankenPHP early-hints case and one alternate IPv6 build case.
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
After restoring the implementation, the combined supplemental suite passes 262 cases and 628 assertions per backend.
The complete EventDispatcher, DependencyInjection and HttpKernel suites and normal/authoritative CLI/private FPM checks are rerun with the same release extension.
All 8,825 original protected files and all previously committed supplemental tests and fixtures remain unchanged.

## Replacement sequence

| Slice | Scope | Compatibility checks |
| --- | --- | --- |
| HF-01 | ParameterBag lookup, conversion and filtering, implemented at the boundary above | Missing versus null, numeric/binary keys, virtual calls, enums, property hooks, recursive/shared references, filter flags/callbacks and exact exceptions |
| HF-02 | InputBag, implemented at the boundary above | Scalar restrictions, partial writes, reset/destructor order, raw lookup, explicit array flags and request input semantics |
| HF-03 | HeaderBag, ResponseHeaderBag and header helpers, next | Case normalization, repeated values, cookies, cache-control parsing, dates and insertion order |
| HF-04 | Request and its input/file/server bags | Globals, duplication, lazy body parsing, uploads, methods, URI normalization and trusted hosts/proxies |
| HF-05 | Response, cookies, redirects, binary and streamed responses | Status/header/body parity, conditional requests, ranges, file lifecycle and CLI/FPM streaming |
| HF-06 | Sessions, request stack and remaining helpers | PHP session callbacks, storage handlers, reset/destruction, IP checks and complete component integration |

Run the complete original component suite for each slice, with new boundary tests kept separately.
Keep Zend filtering and PCRE semantics where applications rely on them; Rust types must not silently restrict PHP values or byte strings.
Measure only after semantic parity is established, using Composer and OPcache in both backends.

## CI findings

On `6b779ba82c`, both native workflows passed the Rust quality and complete EventDispatcher/boundary comparisons, then failed in the PHP HttpFoundation baseline before the native run.
The hosted image already had mongodb enabled but no MongoDB service or MONGODB_URI.
Fourteen MongoDB cases attempted to skip after the initial connection failure, then their unchanged teardown raised connection errors.
The workflow now supplies an isolated service instead of disabling those tests or expanding the skip inventory.
The service configuration is parsed locally; Docker is not running on the local macOS host, so its Linux execution remains a separate CI result.
PHPStan, Psalm, upstream integration, PHP 8.4 high/low-dependency, PHP 8.5 through 8.7 and both Windows jobs passed on that revision.
Fabbot still requests punctuation in the frozen lifecycle fixture; it remains unchanged.
