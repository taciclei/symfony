# HttpFoundation native slices

EventDispatcher passed both Linux workflows on `32f943b15a`, including complete DI/HttpKernel comparisons and normal/authoritative CLI/FPM lifecycle checks.
The first HttpFoundation slice now moves ParameterBag lookup, conversion policy and filtering into Rust.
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
CI installs Redis 6.3.0, igbinary and memcached PHP extensions; the latter two enable additional unchanged cases when available.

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
The combined supplemental suite has 238 cases and 573 assertions per backend.
The complete EventDispatcher, DependencyInjection and HttpKernel suites and normal/authoritative CLI/private FPM checks are rerun with the same release extension.
All 8,825 original protected files and all previously committed supplemental tests and fixtures remain unchanged.

## Replacement sequence

| Slice | Scope | Compatibility checks |
| --- | --- | --- |
| HF-01 | ParameterBag lookup, conversion and filtering, implemented at the boundary above | Missing versus null, numeric/binary keys, virtual calls, enums, property hooks, recursive/shared references, filter flags/callbacks and exact exceptions |
| HF-02 | InputBag | Scalar restrictions, inherited native filtering, callback rules and request input semantics |
| HF-03 | HeaderBag, ResponseHeaderBag and header helpers | Case normalization, repeated values, cookies, cache-control parsing, dates and insertion order |
| HF-04 | Request and its input/file/server bags | Globals, duplication, lazy body parsing, uploads, methods, URI normalization and trusted hosts/proxies |
| HF-05 | Response, cookies, redirects, binary and streamed responses | Status/header/body parity, conditional requests, ranges, file lifecycle and CLI/FPM streaming |
| HF-06 | Sessions, request stack and remaining helpers | PHP session callbacks, storage handlers, reset/destruction, IP checks and complete component integration |

Run the complete original component suite for each slice, with new boundary tests kept separately.
Keep Zend filtering and PCRE semantics where applications rely on them; Rust types must not silently restrict PHP values or byte strings.
Measure only after semantic parity is established, using Composer and OPcache in both backends.
