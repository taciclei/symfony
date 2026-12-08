# HttpFoundation preparation

No HttpFoundation class has been replaced yet.
The EventDispatcher inventory is in `EVENT_DISPATCHER.md`; its final source has passed local release checks and has CI running.

## Reference environment

The complete unchanged HttpFoundation suite runs from its original XML configuration with the locked integration runtime and PHP 8.5.6.
The initial run exposed missing Doctrine DBAL and Predis packages in that runtime.
Both are declared development dependencies of the original component, so the integration manifest now includes `doctrine/dbal:^4.3` and `predis/predis:^2.0`.
The lock adds DBAL 4.6.0 and Predis 2.4.1 without updating existing packages.
Doctrine remains PHP.
The EventDispatcher DI/HttpKernel and normal/authoritative CLI/FPM gates pass again with these dependencies.

The resulting PHP reference run reports 2,420 tests, 4,388 assertions, no failures or errors, 131 skipped tests and one PHPUnit runner deprecation.
With `--fail-on-phpunit-deprecation`, its exit code is still 1; this is not a passing component gate.
PHPUnit 13.5.2 reports the original class-level Group attribute on AbstractRedisSessionHandlerTestCase, whose inheritance behavior changes in PHPUnit 14.
The test and attribute remain unchanged, and no deprecation suppression was added.

The skips include unavailable Redis/Relay/Memcached/MongoDB environments, igbinary, FrankenPHP and an IPv6 configuration-specific case.
The JUnit file contains 2,403 testcase elements and 114 skipped testcase elements, which do not include every class-level skip counted in the runner summary.
A future comparison runner must account for those class-level results explicitly rather than equating testcase count with the full test inventory.
Resolve the runner compatibility finding, configure the required integration services, record exact skip identities/reasons and compare the complete suite in PHP and native modes before claiming a successful HttpFoundation reference gate.
Do not add filters, exclusions or edits to the existing suite to obtain a passing result.

## Replacement sequence

| Slice | Scope | Compatibility checks |
| --- | --- | --- |
| HF-01 | ParameterBag lookup, key enumeration and value conversion | Missing versus null, numeric/binary keys, virtual get/filter calls, stringable values, enums, typed references and property hooks |
| HF-02 | InputBag and filtering | Scalar restrictions, nested arrays, recursive references, filter flags/callbacks, PCRE behavior and exact exceptions |
| HF-03 | HeaderBag, ResponseHeaderBag and header helpers | Case normalization, repeated values, cookies, cache-control parsing, date behavior and insertion order |
| HF-04 | Request and its input/file/server bags | Creation from globals, duplication, lazy body parsing, uploads, methods, URI normalization and trusted hosts/proxies |
| HF-05 | Response, cookies, redirects, binary and streamed responses | Status/header/body parity, conditional requests, ranges, file lifecycle and streamed output under CLI/FPM |
| HF-06 | Sessions, request stack and remaining helpers | PHP session callbacks, storage handlers, reset/destruction, IP checks and complete component integration |

Run the complete original component suite for each slice, with new boundary tests kept separately.
Preserve PHP property operations when a reference-based replacement changes hook invocation or initialization behavior, as demonstrated by the GenericEvent regression.
Keep Zend filtering and PCRE semantics where applications rely on them; Rust types must not silently restrict PHP values or byte strings.
Measure only after semantic parity is established, using Composer and OPcache in both backends.
