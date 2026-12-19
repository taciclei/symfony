# Routing

## Route collection priorities

[RouteCollection::all()](../src/Symfony/Component/Routing/RouteCollection.php) asks [Rust](src/routing.rs) to order the current route map whenever priorities are present. The same method serves iteration, imports and matchers. Collections with no priorities still return the stored map immediately. The public class, mutators, aliases, defaults, inline callbacks, loaders and matcher remain in PHP. The generator now shares the relative path calculation described below.

The priority lookup uses the original integer or binary string key and defaults to zero. A stable descending sort preserves insertion order across ties, including replacements and imports. It handles the full range of PHP integers. Collections of one or two routes need no temporary sorting vector. An ordered map with its iterator at the start can share the original array through Zend copy-on-write. A new map keeps the original next integer key after removals.

The [Zend bridge](src/zend_bridge.c) exposes the two arrays for the duration of a call. PHP owns the route objects and the published map. Rust caches no objects between calls. PHP handles references inside the route map, unusual restored values, non-integer priorities and instrumented execution. The PHP adapter remembers how the first prioritized call resolved `uksort`. A namespace override installed before that point still receives the original comparison callback.

## Compatibility checks

The [integration runner](tools/test-event-dispatcher-integrations.py) compares identities, assertion counts and skips for the entire original Routing suite. The [preload entry point](integration/routing-preload.php) loads both RouteCollection and Route. The routing processes use a 512 MiB memory limit for the large compiled generator fixture. OPcache file protection keeps consecutive dumps written to the same file from reusing stale code.

```sh
python3 rust/tools/check-tests.py
python3 rust/tools/test-event-dispatcher-integrations.py --routing --extension rust/target/release/libsymfony_rust.so
python3 rust/tools/test-event-dispatcher-integrations.py --routing --preload --extension rust/target/release/libsymfony_rust.so
python3 rust/tools/check-tests.py
```

On macOS arm64, PHP 8.5.6 and a PHP 8.5.14 debug build passed the following checks per backend, both before and after preload. Use `libsymfony_rust.dylib` on macOS.

| Suite | Tests | Assertions | Skips |
| --- | ---: | ---: | ---: |
| Original Routing | 1,709 | 3,421 | 0 |
| [Additional priority cases](tests/RouteCollectionPriorityTest.php) | 6 | 24 | 0 |

[Isolated processes](integration/route-sort.php) also check overrides installed at startup, after a read with no priorities and after an actual sort. They exercise the comparison fallback after each binding. Reversing the native priority order in a separate build broke two original tests and two additional cases in both modes. All existing tests stayed unchanged.

A local differential check compared 16,384 sequences of insertion, replacement, removal, iteration, snapshots and numeric appends per CLI and FPM mode. The pinned sources, PHP adapter and native extension produced identical results. Each FPM worker handled 64 requests of 256 sequences with 128 object lifetime checks in total.

## Performance

The [benchmark](benchmarks/route-collection.php) checks route order and identity outside the timed loop. It measures repeated reads, iterator copies and replacement followed by a read. Replacement adds an extra high-priority route to the initial collection, then removes and reinserts that name through `add()` on every timed iteration. The [shared benchmark runner](tools/benchmark-event-dispatcher.py) extracts Route and RouteCollection from the pinned commit. It alternates backend order across fresh processes and rejects missing, duplicate or invalid samples.

```sh
python3 rust/tools/benchmark-event-dispatcher.py --routing --rounds 11 --iterations 10000 --json routing.json
```

The local release build used OPcache with PHP 8.5.6. Each round ran up to 10,000 operations per case, scaled down for larger collections. Both the standard run and a separate preloaded run recorded lower native times in every round of all 18 cases. The table shows medians in nanoseconds per operation.

| Operation and starting size | PHP | Native | PHP preloaded | Native preloaded |
| --- | ---: | ---: | ---: | ---: |
| all 1 | 142.4 | 102.7 | 141.8 | 102.4 |
| iterate 1 | 255.6 | 213.7 | 254.5 | 214.3 |
| replace 1 | 333.0 | 287.2 | 335.4 | 285.3 |
| all 2 | 213.7 | 120.6 | 214.1 | 120.9 |
| iterate 2 | 354.6 | 260.9 | 355.5 | 263.1 |
| replace 2 | 469.2 | 366.1 | 465.8 | 365.6 |
| all 8 | 541.2 | 263.0 | 540.7 | 263.5 |
| iterate 8 | 751.5 | 474.5 | 756.1 | 480.9 |
| replace 8 | 987.6 | 604.5 | 986.0 | 606.3 |
| all 32 | 3415.3 | 803.0 | 3420.8 | 799.7 |
| iterate 32 | 3916.1 | 1325.8 | 3923.9 | 1302.6 |
| replace 32 | 6217.9 | 1741.6 | 6202.1 | 1738.0 |
| all 256 | 71182.4 | 5645.7 | 71455.0 | 5582.1 |
| iterate 256 | 74443.9 | 8979.6 | 74524.4 | 8897.2 |
| replace 256 | 130186.2 | 12190.2 | 129518.3 | 12105.1 |
| all 1024 | 381744.1 | 22517.1 | 382296.5 | 22370.2 |
| iterate 1024 | 395349.4 | 38860.0 | 393849.9 | 38838.7 |
| replace 1024 | 611366.5 | 51278.3 | 612419.3 | 50287.4 |

The existing EventDispatcher and controller comparisons recorded 23 of 23 and four of four gains. The five-round HttpFoundation run recorded 730 gains in 731 cases. The missing signature check took 456.2 ns compared with 453.5 ns in PHP. All 731 cases improved in the seven-round repeat. The separate 17-round repeat of the first 30 cases recorded 30 gains, including 443.3 ns compared with 462.6 ns for the missing signature. An additional forced tracing JIT run passed all 1,692 HTTP checks with the extension. The two property hook count failures in PHP alone also reproduced on the pinned sources.

The Rust workflow publishes the Linux Routing samples separately. The [component performance requirement](DEVELOPMENT_PLAN.md#component-performance-requirement) covers the other Routing operations as their implementations land. These results apply to prioritized collections.

## Relative URL generation

[UrlGenerator](../src/Symfony/Component/Routing/Generator/UrlGenerator.php) and [Request](src/http_foundation/request/assembly.rs) share [RelativePath](src/relative_path.rs). It compares complete directory segments as bytes, counts the remaining parent directories and keeps the final target component even when it is empty. A sibling path borrows the suffix until Zend copies it. The renderer adds `./` to an ambiguous first segment, including a colon before the first slash, leading whitespace or a backslash. It preserves empty segments, percent escapes, binary names and literal dot components.

The two PHP entry points have distinct contracts. A request returns an unrooted target unchanged. The generator computes a relative reference for that target. Both handle equal paths before removing a leading slash.

### PHP bindings

PHP can resolve a namespace function differently at each call site. The [Routing adapter](src/routing.rs) records only a bit mask in a PHP method static local. It never keeps application strings or callbacks across requests. On first reaching a new conditional call, the adapter lets the original code establish the VM bindings until all sites are known to use builtins. This includes separate sites for stripping leading slashes and locating a colon and a slash. An application override discovered at a new site keeps the PHP path active. The original VM calls retain prior bindings even when OPcache shares them.

The [binding comparison](integration/route-relative.php) checks eight declaration sequences in fresh processes. With OPcache disabled, installing a `strpos` override after a colon-free target can affect the search for the slash. OPcache can share the earlier binding. The runner compares each backend using the same OPcache settings.

### Checks and measurements

The unchanged Routing suite passed 1,709 tests and 3,421 assertions per backend, with and without preload. [18 additional cases](tests/RouteRelativePathTest.php) passed 297 assertions, including every leading byte, separate request and generator behavior and a change to the live routing context. The PHP 8.5.14 debug build also passed both groups. Moving the common boundary one byte earlier in an isolated extension broke 17 original UrlGenerator tests and ten additional cases in both modes.

A local differential comparison checked 16,384 path sequences per CLI configuration with OPcache off, on, preloaded, under tracing JIT and under tracing JIT with preload. Private FPM workers matched the same sequences over 64 requests per mode. A further 64 requests per worker alternated early and late function declarations. Both FPM checks ran with and without preload. The pinned checkout, PHP adapter and native release produced the same outputs in each configuration.

The [previous Linux run](https://github.com/taciclei/symfony/actions/runs/50488170795/job/155784920248) on `013ae5531f` covered 18 prioritized collections and measured gains in all 18. Reading 1,024 routes took 30.6 µs compared with 333.9 µs in pinned PHP. The same run recorded 23 gains in 23 EventDispatcher cases and 729 in 731 HttpFoundation cases. A missing request body took 453.9 ns compared with 453.8 ns in PHP. Reading the empty charset list took 33.7 ns compared with 32.1 ns in PHP. A separate local comparison at 17 rounds of 24,000 calls recorded gains in all 75 HTTP cases, including those two.

The [relative URL benchmark](benchmarks/route-relative.php) adds 16 path comparisons and two full URL generations to the priority cases. It verifies the returned strings, source paths, backend and OPcache. The command above now measures all 36 Routing cases. These figures describe repeated calls after the PHP method has resolved the functions it needs. First calls may execute PHP to establish a new binding.

On macOS arm64 with PHP 8.5.6, eleven rounds of 10,000 operations measured the following medians in nanoseconds. The preloaded comparison includes the preceding extension, where UrlGenerator still used PHP.

| Relative URL | PHP | Native | PHP preloaded | Previous preloaded | Native preloaded |
| --- | ---: | ---: | ---: | ---: | ---: |
| sibling | 334.9 | 102.2 | 341.6 | 338.9 | 111.3 |
| parent | 371.0 | 128.2 | 378.4 | 372.5 | 137.3 |
| directory | 282.0 | 124.4 | 289.8 | 287.5 | 133.4 |
| root | 250.9 | 110.2 | 259.7 | 257.8 | 118.6 |
| different | 376.8 | 140.7 | 379.6 | 381.2 | 153.1 |
| unrooted | 300.9 | 139.8 | 307.5 | 304.0 | 148.7 |
| empty | 277.6 | 130.5 | 284.9 | 283.5 | 140.5 |
| double slash | 339.9 | 134.4 | 346.0 | 346.3 | 142.5 |
| first colon | 377.1 | 132.5 | 386.5 | 386.4 | 142.0 |
| other colon | 391.7 | 109.5 | 400.5 | 401.2 | 118.7 |
| space | 341.1 | 133.5 | 349.3 | 347.3 | 141.3 |
| backslash | 333.9 | 132.9 | 337.7 | 338.6 | 142.2 |
| binary | 315.5 | 130.3 | 323.6 | 323.7 | 137.2 |
| partial | 407.9 | 141.3 | 415.1 | 414.4 | 150.5 |
| deep common | 3249.6 | 284.9 | 3255.1 | 3242.5 | 296.3 |
| deep parent | 958.6 | 220.5 | 969.5 | 967.6 | 229.0 |
| generate item | 1388.2 | 1119.2 | 1368.7 | 1357.6 | 1105.1 |
| generate cart | 1004.8 | 807.3 | 979.1 | 977.4 | 793.3 |

The full run recorded 36 lower native medians out of 36 Routing cases. The preloaded comparison recorded 18 gains in the 18 relative path cases. The EventDispatcher and controller comparisons recorded 23 of 23 and 4 of 4 gains. The five-round and seven-round HttpFoundation runs recorded 730 and 731 gains out of 731.
The first run showed no gain on `missing`. The `missing` case measured 462.7 ns with the extension and 454.3 ns in PHP. On the full repeat, it took 449.2 ns compared with 462.2 ns. The 17-round repeat measured 465.5 ns compared with 478.0 ns. The separate tracing JIT run passed all 1,692 focused HTTP tests with the extension. PHP alone reproduced the two earlier property hook count failures on both the unmodified sources and the adapter.

## Route paths and hosts

[Route::setPath() and Route::setHost()](../src/Symfony/Component/Routing/Route.php) let PHP resolve the original namespace functions on the first call. For subsequent calls using the builtins, [Rust](src/routing.rs) searches the pattern bytes for `?`, `<` and `:` with `memchr3`. On paths it removes the six PHP trim bytes at both ends, then removes only the leading slashes. The [Zend bridge](src/zend_bridge.c) reuses the input when it already has a single leading slash, returns the shared `/` for an empty path and joins the slash and remaining bytes once otherwise. Hosts keep every byte and a null host becomes the empty string.

PHP handles the PCRE callback, argument mappings and overridden setters in the original order. After the callback, a remaining marker such as a literal colon sends path trimming back to PHP. The public methods assign the result and clear the compiled route. A throwing setter can leave previous writes visible. Rust holds no route or string beyond the call.

The [13 boundary tests](tests/RoutePathTest.php) make 582 assertions including all 256 boundary bytes, path versus host semantics, compiled state, clones and a setter that writes to the host before throwing. The [binding check](integration/route-path.php) installs overrides before either method, after just one, and after both. The 1,709 original Routing cases and the new tests passed in both backends with ordinary and preloaded PHP 8.5.6 and a PHP 8.5.14 debug build. A separate extension that removed only one leading slash failed the original `RouteTest::testPath` and seven additional tests in both modes.

The pinned classes, the PHP adapter and the extension agreed on 16,384 path and host sequences per CLI mode with OPcache disabled, enabled, preloaded, tracing JIT and preloaded tracing JIT. Each FPM worker handled 64 requests of 256 sequences with 128 object lifetime checks, plus a separate run of 64 requests alternating namespace overrides. Both ordinary and preloaded FPM matched.

The [pattern benchmark](benchmarks/route-pattern.php) measures path changes, complete construction and host changes. It verifies the returned paths and hosts outside the timed loops. Medians below are nanoseconds per operation across 11 rounds of 10,000 calls on macOS arm64 with PHP 8.5.6.

| Operation | PHP | Native | PHP preloaded | Native preloaded |
| --- | ---: | ---: | ---: | ---: |
| path root | 109.4 | 73.6 | 109.4 | 72.7 |
| new root | 517.3 | 462.3 | 513.3 | 462.6 |
| path absolute | 128.2 | 77.8 | 128.4 | 77.5 |
| new absolute | 539.2 | 467.9 | 538.2 | 468.2 |
| path relative | 121.1 | 88.7 | 120.8 | 88.5 |
| new relative | 531.4 | 478.7 | 527.7 | 476.8 |
| path slashes | 129.6 | 91.8 | 130.2 | 91.8 |
| new slashes | 543.2 | 480.2 | 538.0 | 478.9 |
| path empty | 108.9 | 72.2 | 107.7 | 71.8 |
| new empty | 520.9 | 462.9 | 524.3 | 458.4 |
| path spaces | 141.1 | 93.9 | 141.7 | 93.9 |
| new spaces | 552.2 | 484.7 | 555.9 | 482.0 |
| path binary | 127.6 | 76.0 | 127.4 | 75.6 |
| new binary | 539.1 | 467.8 | 537.2 | 465.2 |
| path wide | 267.4 | 86.9 | 265.9 | 85.9 |
| new wide | 680.3 | 483.4 | 676.5 | 480.8 |
| path inline | 747.7 | 720.3 | 749.2 | 720.6 |
| new inline | 1208.7 | 1173.1 | 1203.1 | 1164.2 |
| host absent | 95.0 | 75.0 | 94.6 | 74.2 |
| host empty | 93.6 | 74.9 | 93.8 | 73.4 |
| host name | 99.8 | 74.6 | 99.3 | 73.7 |
| host variable | 101.6 | 74.8 | 101.4 | 74.1 |
| host inline | 721.4 | 712.0 | 722.7 | 715.6 |

The complete run recorded 59 gains across 59 Routing cases, 23 across 23 EventDispatcher cases and 4 across four controller cases. With preload, 23 of the 23 pattern medians were lower. Individual rounds varied, particularly for inline callbacks.

Both the five-round and seven-round HTTP runs recorded lower native medians on all 731 cases. A separate 17-round run covered 91 request and response operations with 91 lower medians. JSON response status reads took 34.7 ns with the extension and 37.8 ns with PHP.
