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

## Route requirement anchors

[Route::sanitizeRequirement()](../src/Symfony/Component/Routing/Route.php) calls [Rust](src/routing/requirement.rs) to remove a single leading `^` or `\A`, followed by a single trailing `$` or `\z`. Symfony removes `\z` only if its first occurrence ends the pattern. Inputs can contain arbitrary bytes. Rust borrows the original string and returns it unchanged when no anchor qualifies. The adapter lets PHP bind each conditional string call on first use and falls back to those calls for namespace overrides.

PHP handles scalar and stringable conversion, localized keys, exception construction and array updates. If a batch fails after a valid write, the earlier write survives and the compiled route remains cached as in the pinned implementation. PCRE still evaluates the resulting requirements.

The [16 new tests](tests/RouteRequirementTest.php) make 94 assertions. They cover repeated anchors, binary input, invalid patterns, partial updates, localized routes and reentrant string conversion. The [namespace checks](integration/route-requirement.php) compare eight binding sequences. A separate build with the wrong start anchor failed two original tests and six additional tests with and without preload. The PHP 8.5.14 debug build passed the 1,709 original cases and all 16 new tests per backend in both modes.

The three backends produced identical results on 16,384 sequences per CLI mode and per FPM mode. Each FPM worker served 64 requests with 128 object lifetime checks. A separate worker alternated namespace overrides across 64 requests. Both ordinary and preloaded FPM matched.

The [benchmark](benchmarks/route-requirement.php) times repeated calls to `setRequirement()` and `addRequirements()` on an existing route. Medians are nanoseconds per operation across 11 rounds of 10,000 calls with PHP 8.5.6 on macOS arm64.

| Operation | PHP | Native | PHP preloaded | Native preloaded |
| --- | ---: | ---: | ---: | ---: |
| require plain | 145.6 | 121.6 | 144.6 | 119.7 |
| add plain | 164.0 | 142.1 | 164.1 | 141.9 |
| require caret | 146.7 | 134.2 | 146.2 | 133.4 |
| add caret | 168.0 | 157.0 | 166.5 | 156.5 |
| require dollar | 147.3 | 134.5 | 145.6 | 134.2 |
| add dollar | 169.2 | 156.7 | 166.4 | 158.2 |
| require both | 155.2 | 135.3 | 155.6 | 132.2 |
| add both | 177.3 | 157.0 | 177.5 | 155.3 |
| require absolute | 194.5 | 136.1 | 193.8 | 136.2 |
| add absolute | 215.5 | 160.1 | 215.1 | 160.2 |
| require mixed | 169.5 | 133.4 | 169.5 | 133.5 |
| add mixed | 188.4 | 155.1 | 191.9 | 157.3 |
| require inner | 148.8 | 121.9 | 149.1 | 123.1 |
| add inner | 169.4 | 143.2 | 169.4 | 143.7 |
| require binary | 152.8 | 129.7 | 153.8 | 130.9 |
| add binary | 175.1 | 154.3 | 175.8 | 155.0 |
| require wide | 157.5 | 132.2 | 155.4 | 133.8 |
| add wide | 180.1 | 159.8 | 178.6 | 160.5 |

The complete run recorded 77 gains across 77 Routing cases, 23 across 23 EventDispatcher cases and 4 across four controller cases. With preload, 18 of the 18 requirement medians were lower.

Both complete HTTP runs recorded lower native medians on all 731 cases. The first used five rounds and the repeat used seven. The focused comparisons recorded 91 gains over 91 request and response cases in 17 rounds and 82 gains over 82 cases in 13 rounds.

### Inline constraints and HTTP comparisons

In the [preceding Linux run](https://github.com/taciclei/symfony/actions/runs/50490823199/job/155793318331), three of 59 Routing medians were higher with the extension. All three execute `sanitizeRequirement()`. The local results below include the change to this method. The machines differ, so compare the two backends within each run.

| Case | Linux PHP | Linux native before | macOS PHP | macOS native after |
| --- | ---: | ---: | ---: | ---: |
| path inline | 775.9 | 780.4 | 743.5 | 685.9 |
| new inline | 1170.3 | 1174.3 | 1206.4 | 1137.6 |
| host inline | 733.5 | 743.1 | 715.8 | 683.0 |

The six HTTP cases with slower Linux medians at the preceding commit were included in the targeted macOS runs. The table shows nanoseconds per operation.

| Case | Linux PHP | Linux native | macOS PHP | macOS native |
| --- | ---: | ---: | ---: | ---: |
| early | 49.1 | 52.0 | 62.2 | 58.8 |
| matchMissing | 63.5 | 66.8 | 90.4 | 81.6 |
| bodyForm | 89.7 | 91.1 | 115.7 | 98.4 |
| readerRequestUri | 30.7 | 33.3 | 40.5 | 35.4 |
| parameterMap | 32.2 | 34.2 | 44.9 | 37.7 |
| parameterDefault | 40.5 | 42.0 | 55.1 | 48.4 |

## HTTP methods and schemes

[Route::setMethods() and Route::setSchemes()](../src/Symfony/Component/Routing/Route.php) check namespace bindings separately on first use. With the standard callbacks and no execution observers, an empty list keeps its original PHP array and append position. Other lists use the extension when supported. When the builtins are available, [Rust](src/routing/rules.rs) uppercases methods and lowercases schemes using ASCII rules. It reuses short strings already in the requested case and converts other strings in private storage. A one-byte PHP string can be shared across the request.

The [Zend bridge](src/zend_bridge.c) preserves the keys, order and duplicates of the input. A previously emptied array keeps its next append index. Nonempty maps get the new iterator and append state of `array_map`. If a value needs PHP conversion or a reference is encountered, Zend discards any partial map and PHP runs the original call. Overridden functions, observers and conversion failures retain the PHP execution path. The original methods assign the result and clear compiled state.

The [16 new cases](tests/RouteRulesTest.php) make 1,189 assertions, including every one-byte value, references, sparse arrays, conversion callbacks and exceptions. The [binding checks](integration/route-rules.php) cover overrides installed before either method, after just one and after both. PHP 8.5.6 and a PHP 8.5.14 debug build passed the 1,709 original Routing cases and the new tests in both backends with and without preload. A separate extension that lowercased mixed-case methods failed two original tests and nine new tests in both modes.

The pinned source, PHP adapter and native extension matched on 16,384 sequences per CLI mode and per FPM mode. Each FPM worker served 64 requests with 128 object lifetime checks. A separate worker alternated namespace overrides across 64 requests. Ordinary and preloaded FPM both matched.

The [benchmark](benchmarks/route-rules.php) checks output outside the timed loops. Medians are nanoseconds per operation across 11 rounds of 10,000 calls with PHP 8.5.6 on macOS arm64.

| Operation | PHP | Native | PHP preloaded | Native preloaded |
| --- | ---: | ---: | ---: | ---: |
| methods empty | 80.9 | 75.4 | 81.0 | 75.3 |
| schemes empty | 81.1 | 75.1 | 80.2 | 73.5 |
| methods single | 123.7 | 101.1 | 123.6 | 101.0 |
| schemes single | 116.8 | 91.1 | 116.7 | 91.0 |
| methods upper | 117.1 | 90.9 | 116.5 | 91.0 |
| schemes upper | 123.2 | 100.5 | 123.5 | 100.3 |
| methods list | 121.1 | 95.2 | 121.1 | 95.0 |
| schemes list | 133.4 | 117.5 | 133.6 | 117.9 |
| methods lower | 134.1 | 118.6 | 133.6 | 119.2 |
| schemes lower | 120.8 | 94.7 | 120.7 | 94.6 |
| methods mixed | 169.3 | 145.6 | 169.0 | 145.6 |
| schemes mixed | 174.6 | 150.2 | 174.6 | 150.1 |
| methods keys | 155.9 | 136.5 | 156.5 | 137.7 |
| schemes keys | 159.3 | 143.4 | 160.0 | 142.4 |
| methods binary | 127.0 | 105.9 | 127.2 | 105.7 |
| schemes binary | 126.8 | 107.2 | 127.0 | 107.2 |
| methods wide | 120.0 | 107.8 | 119.9 | 108.3 |
| schemes wide | 119.4 | 108.1 | 119.5 | 108.2 |
| methods eight | 262.1 | 217.2 | 262.2 | 217.0 |
| schemes eight | 260.9 | 213.2 | 262.0 | 213.4 |
| methods many | 1392.0 | 1108.4 | 1395.7 | 1107.5 |
| schemes many | 1390.2 | 1087.3 | 1398.0 | 1087.2 |

Across 11 rounds the extension recorded lower medians on all 99 Routing, 23 EventDispatcher and four controller cases. All 22 method and scheme cases also gained with preload. The two complete HTTP runs recorded 731 gains across 731 cases in five and seven rounds. The targeted runs recorded gains on all 91 cases over 17 rounds and all 82 cases over 13 rounds.

The [preceding Linux comparison](https://github.com/taciclei/symfony/actions/runs/50491881084/job/155796360039) recorded three slower HTTP medians. These cases are shown alongside the targeted macOS runs. Compare PHP and native times on the same machine.

| Case | Linux PHP | Linux native | macOS PHP | macOS native |
| --- | ---: | ---: | ---: | ---: |
| bodyForm | 89.5 | 91.0 | 113.6 | 96.9 |
| parameterDefault | 40.3 | 43.7 | 55.9 | 50.2 |
| serverPresent | 31.3 | 31.6 | 47.0 | 43.6 |

## Route aliases

[RouteCollection::get()](../src/Symfony/Component/Routing/RouteCollection.php) still returns a direct hit or a missing route from PHP. For an alias, [Rust](src/routing/alias.rs) follows the live table using PHP key conversion and byte-exact comparisons. Brent's algorithm uses constant extra space and linear time to reach a destination or detect a cycle. On failure it finds the first repeated name and returns the cycle in order, without the prefix. PHP throws the original exception.

[CompiledUrlGeneratorDumper](../src/Symfony/Component/Routing/Generator/Dumper/CompiledUrlGeneratorDumper.php) starts each traversal at the first target. This affects the order of the names in a circular reference error. Each alias is compiled separately so a chain of N aliases can still require quadratic work to compile all N entries. No resolved name survives a call. Mutating a route, replacing an alias or changing a subsequent hop in a deprecation handler remains visible.

The [Zend bridge](src/zend_bridge.c) caches the concrete Alias class and declared property offsets only within a request. Subclasses, lazy aliases, referenced properties, deprecations, observers and namespace overrides keep PHP in charge of observable calls. Lookup and compilation bind `array_search` independently.

The [35 new cases](tests/RouteAliasTest.php) make 87 assertions. They cover binary and numeric route names, replacement, cloning, missing targets, cycles with different prefix lengths, deprecations, overrides and lazy objects. Disabling cycle detection in an isolated build failed the original numeric cycle test and 30 additional cases both before and after preload. The PHP 8.5.14 debug build passed the 1,709 original tests and the added cases in PHP and native modes, with and without preload.

The pinned source, PHP adapter and extension agreed on 16,384 sequences per CLI and FPM mode. Each FPM worker served 64 requests with 128 object lifetime checks. The [namespace checks](integration/route-alias.php) include five binding orders, repeated under FPM across 64 requests. CLI checks also covered OPcache off and tracing JIT.

The [benchmark](benchmarks/route-alias.php) checks route identity, exact cycle messages and compiled output outside the timed loops. Values are median nanoseconds per operation over 11 rounds on macOS arm64 with PHP 8.5.6 and OPcache. Each round runs up to 10,000 operations per backend, with fewer for long chains and full compilation. The two length-zero cases measure PHP wrapper overhead.

| Operation | PHP | Native | PHP preloaded | Native preloaded |
| --- | ---: | ---: | ---: | ---: |
| route chain 0 | 50.1 | 48.9 | 50.3 | 49.6 |
| absent chain 0 | 40.4 | 39.3 | 40.6 | 39.8 |
| route chain 1 | 140.4 | 103.5 | 141.1 | 103.1 |
| absent chain 1 | 131.0 | 91.3 | 129.4 | 92.8 |
| route chain 2 | 225.6 | 119.3 | 221.7 | 119.4 |
| absent chain 2 | 218.3 | 112.1 | 213.6 | 110.1 |
| route chain 4 | 430.9 | 152.4 | 428.4 | 152.8 |
| absent chain 4 | 427.2 | 152.1 | 427.2 | 148.6 |
| route chain 8 | 890.4 | 219.4 | 894.0 | 220.0 |
| absent chain 8 | 884.2 | 216.9 | 892.1 | 210.9 |
| route chain 32 | 5312.0 | 629.7 | 5263.9 | 618.9 |
| absent chain 32 | 4627.3 | 513.9 | 4628.9 | 505.8 |
| route chain 128 | 47010.2 | 2068.9 | 46646.4 | 2068.4 |
| absent chain 128 | 38773.0 | 1754.8 | 38313.6 | 1752.7 |
| route chain 512 | 511095.9 | 8375.0 | 503016.7 | 7595.8 |
| absent chain 512 | 506070.9 | 8154.2 | 499125.0 | 7462.5 |
| cycle 2 | 639.5 | 577.0 | 639.2 | 577.5 |
| cycle 4 | 851.6 | 743.9 | 853.1 | 728.3 |
| cycle 8 | 1393.9 | 1035.0 | 1363.9 | 1021.3 |
| cycle 32 | 6048.7 | 2845.7 | 6010.7 | 2853.6 |
| cycle 128 | 48761.7 | 9167.2 | 48132.5 | 9247.9 |
| cycle 512 | 514966.6 | 39133.3 | 514062.5 | 38170.9 |
| compile aliases 2 | 847.6 | 791.6 | 835.1 | 806.0 |
| compile aliases 8 | 6101.0 | 3537.9 | 5976.5 | 3441.0 |
| compile aliases 32 | 92532.3 | 20939.8 | 89245.4 | 20532.4 |
| compile aliases 128 | 2605687.5 | 178479.2 | 2620062.5 | 178083.2 |

Across 11 rounds, 125 of 125 Routing, 23 of 23 dispatch and all four controller cases had lower native medians. With preload, 26 of 26 alias cases had lower native medians. The two full HTTP comparisons measured 729 and 731 gains out of 731 cases in five and seven rounds. The targeted checks measured 91 of 91 over 17 rounds, 83 of 83 over 13 rounds and 66 of 66 over 17 rounds.

The first HTTP run measured slightly higher native medians for two cases. Both improved on the two longer runs. All values below are nanoseconds per operation.

| Case | Five rounds PHP | Native | Seven rounds PHP | Native | 17 rounds PHP | Native |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| virtual expression | 249.0 | 252.8 | 250.7 | 246.5 | 251.8 | 248.5 |
| limit empty | 741.1 | 745.8 | 742.6 | 724.2 | 748.6 | 728.4 |

The [preceding Linux measurements](https://github.com/taciclei/symfony/actions/runs/50515321804/job/155868745017) included three slower cases. The local measurements below come from the 11-round Routing run and the 13-round HTTP run. Compare PHP and native values on the same host. The next Linux run will include the empty-list change.

| Case | Linux PHP | Linux native | macOS PHP | macOS native |
| --- | ---: | ---: | ---: | ---: |
| schemes empty | 61.8 | 63.3 | 83.2 | 68.9 |
| statusReference | 37.6 | 38.6 | 50.6 | 47.8 |
| mimeUnknown | 47.3 | 48.6 | 64.2 | 56.2 |

## Route capture defaults

[UrlMatcher::mergeDefaults()](../src/Symfony/Component/Routing/Matcher/UrlMatcher.php) keeps the protected method and its override points. [Rust](src/routing/defaults.rs) selects named captures in insertion order. Numeric indexes and null values leave the defaults untouched. Empty strings, zero and false can replace a default. The ordinary and traceable matchers use this method for attributes. The compiled matcher also calls it for host captures.

The [Zend bridge](src/zend_bridge.c) reuses the destination until the first write. One ordinary named value can supply the result directly when both the cursor and numeric append position agree with a newly populated destination. Otherwise Zend copies the defaults once and updates the private copy. If a target is a reference, PHP performs the original assignments in order. This matters when an earlier write changes a later capture or violates a typed property. PHP also handles observers and indirect slots.

The [35 new cases](tests/RouteDefaultsTest.php) make 140 assertions covering captures, references, object identity, order, binary keys, cursor and append state, exceptions and method overrides. The [integration runner](tools/test-event-dispatcher-integrations.py) checks for the native helper and verifies that the normal and compiled matchers have the requested preload state. When run directly with the earlier generator preload file, the probe reported both matcher classes absent in PHP and native modes. The new preload file loaded both classes in both modes. An isolated build that skipped string captures broke 98 cases in the original UrlMatcher suite and 18 of the new cases, before and after preload.

Both PHP 8.5.6 and a PHP 8.5.14 debug build passed the 1,709 original Routing cases and the new tests with and without preload. The pinned source, PHP adapter and native extension matched on 16,384 sequences per CLI and FPM mode. Each FPM worker served 64 requests with 128 object lifetime checks. The CLI comparison included OPcache off and tracing JIT.

The [benchmark](benchmarks/route-defaults.php) checks values and key order outside the timed loops. The last three cases exercise route selection through `match()`. The table shows median nanoseconds per operation over 15 alternating rounds of 25,000 calls on macOS arm64 with PHP 8.5.6 and OPcache. A small difference on the root route can fall within run variation.

| Operation | PHP | Native | PHP preloaded | Native preloaded |
| --- | ---: | ---: | ---: | ---: |
| capture empty | 42.9 | 40.9 | 42.8 | 40.9 |
| capture numbers | 57.5 | 52.2 | 56.8 | 51.7 |
| capture null | 58.0 | 54.7 | 57.9 | 54.6 |
| capture new | 78.6 | 52.8 | 78.1 | 52.1 |
| capture replace | 83.8 | 80.6 | 82.4 | 80.2 |
| capture binary | 107.7 | 91.6 | 107.1 | 90.8 |
| capture host | 116.2 | 92.3 | 115.5 | 91.5 |
| capture path | 121.4 | 90.5 | 121.7 | 90.6 |
| capture both | 155.8 | 107.9 | 155.1 | 108.1 |
| capture wide | 793.0 | 433.1 | 791.7 | 434.3 |
| capture collisions | 759.2 | 392.2 | 757.0 | 388.2 |
| match page | 1017.0 | 1012.9 | 1019.1 | 1012.3 |
| match item | 1452.7 | 1422.3 | 1449.9 | 1418.9 |
| match news | 1787.9 | 1698.4 | 1787.8 | 1697.3 |

Over 11 rounds, native medians were lower for 138 of 139 Routing cases, all 14 preloaded capture and match cases, all 23 dispatch cases and all four controller cases. Both full HTTP runs recorded lower native medians for all 731 cases over five and seven rounds. A targeted 17-round HTTP comparison measured gains on all 91 cases.

A direct route lookup without aliases (`route chain 0`) measured 50.2458 ns in PHP and 50.2500 ns with the extension. It uses the PHP lookup path on both sides. A repeat over 21 rounds with up to 50,000 calls per round measured 52.08 ns and 51.03 ns respectively. All 26 alias cases had lower native medians in that run.

The [preceding Linux comparison](https://github.com/taciclei/symfony/actions/runs/50517311332/job/155874895332) measured form payload reads at 146.6 ns in PHP and 148.6 ns with the extension. The local 17-round repeat measured 119.3 ns and 100.7 ns respectively. The two environments can give different results on this short operation.

## Optional trailing slashes

[UrlMatcher](../src/Symfony/Component/Routing/Matcher/UrlMatcher.php) and [TraceableUrlMatcher](../src/Symfony/Component/Routing/Matcher/TraceableUrlMatcher.php) prepare the same expression for PCRE. [Rust](src/routing/matcher.rs) finds the last dollar byte and reports whether a slash immediately precedes it. [Zend](src/zend_bridge.c) copies the prefix, `/?$` and the original suffix into one string and returns it with the flag. PHP keeps the PCRE call, captures, method restrictions, redirects and trace messages.

Each matcher resolves its PHP functions on first use. Calls with namespaced overrides or execution observers stay in PHP. Missing or initial dollar bytes also take the PHP path to preserve negative offsets and diagnostics for custom compilers. [Six integration cases](integration/route-slash.php) check early and late bindings and compare the exact bytes passed to PCRE. The [preload script](integration/route-trace-preload.php) also loads the traceable matcher.

[24 cases](tests/RouteSlashTest.php) make 110 assertions about paths, traces, redirects, catch-all routes, allowed methods and custom compiler output. An isolated build with an inverted trailing slash flag broke 97 of the original UrlMatcher cases and 18 of the new ones, with and without preload. Both PHP 8.5.6 and a PHP 8.5.14 debug build passed the 1,709 original Routing cases and the new tests in both modes.

The pinned PHP sources, current PHP adapters and native build agreed on 16,384 sequences per CLI and FPM mode. Each FPM worker handled 64 requests with 128 object lifetime checks. A second series alternated function overrides on 64 requests per worker. The CLI comparison included OPcache off and tracing JIT.

The [benchmark](benchmarks/route-slash.php) times complete calls to `match()` and `getTraces()`. The prefix and many cases try four and sixteen unsuccessful candidates first. The table shows median nanoseconds per call across 13 alternating rounds with a budget of 14,000 iterations per round on macOS arm64 with PHP 8.5.6 and OPcache. The benchmark divides that budget by the number of candidates and halves it again for tracing.

| Operation | PHP | Native | PHP preloaded | Native preloaded |
| --- | ---: | ---: | ---: | ---: |
| slash root | 1005.5 | 991.0 | 988.6 | 964.6 |
| trace root | 1153.4 | 1120.7 | 1118.4 | 1107.7 |
| slash file | 1064.7 | 1025.2 | 1044.2 | 1018.9 |
| trace file | 1197.9 | 1156.9 | 1189.2 | 1149.4 |
| slash directory | 1112.4 | 1086.6 | 1092.8 | 1069.4 |
| trace directory | 1264.7 | 1224.2 | 1229.6 | 1206.0 |
| slash item | 1215.8 | 1134.7 | 1190.5 | 1109.3 |
| trace item | 1355.4 | 1281.3 | 1350.7 | 1273.6 |
| slash end | 1429.0 | 1354.1 | 1401.5 | 1328.1 |
| trace end | 1557.3 | 1495.2 | 1539.4 | 1459.3 |
| slash extension | 1324.7 | 1211.0 | 1305.2 | 1191.2 |
| trace extension | 1471.5 | 1363.1 | 1441.6 | 1335.4 |
| slash prefix | 2412.0 | 2288.4 | 2383.6 | 2223.9 |
| trace prefix | 28035.6 | 26426.1 | 27545.9 | 26198.7 |
| slash many | 5932.6 | 5548.5 | 5839.7 | 5454.7 |
| trace many | 106503.2 | 101430.5 | 105245.9 | 99266.5 |
| slash wide | 1477.2 | 1407.8 | 1460.7 | 1383.3 |
| trace wide | 1620.6 | 1562.2 | 1607.5 | 1531.2 |

Across 11 rounds, 157 of 157 Routing cases, 18 of 18 preloaded match and trace cases, 23 of 23 dispatch cases and 4 of 4 controller cases recorded lower native medians. The two complete HTTP runs recorded 730 and 731 gains out of 731 cases over five and seven rounds. Targeted HTTP runs measured 91 of 91 over 17 rounds and 74 of 74 over 19 rounds.

The five-round HTTP comparison measured `virtual expression` at 244.2 ns with PHP and 248.5 ns with the extension. The seven-round comparison measured 244.6 ns and 238.7 ns. The 19-round comparison with 30,000 calls per round measured 258.1 ns and 256.0 ns.

All 18 focused cases had lower medians than pinned PHP and the previous extension on this machine, both before and after preload. Small differences can vary between runs. The [preceding Linux comparison](https://github.com/taciclei/symfony/actions/runs/50518685407/job/155879229460) recorded higher native medians on the six cases below. A 21-round local comparison recorded 40 gains across the 40 alias, capture and match cases. The HTTP rows come from the targeted runs described above. The direct route lookup uses the PHP path on both sides.

| Operation | Linux PHP (ns) | Linux native (ns) | Local PHP (ns) | Local native (ns) |
| --- | ---: | ---: | ---: | ---: |
| `route chain 0` | 63.5 | 63.6 | 52.5 | 51.9 |
| `capture replace` | 94.1 | 95.9 | 83.6 | 81.1 |
| `match page` | 1763.7 | 1769.8 | 1021.9 | 1006.4 |
| `inheritedDirectiveHas` | 66.3 | 68.4 | 53.9 | 47.6 |
| `noCacheDirective` | 80.0 | 81.8 | 73.1 | 64.5 |
| `bodyForm` | 145.5 | 152.1 | 115.3 | 101.1 |

## Route defaults and options

[Route](../src/Symfony/Component/Routing/Route.php) keeps its PHP arrays, locale checks, compiler option and cache invalidation. The four bulk methods call a [Rust planner](src/routing/values.rs) through the [Zend bridge](src/zend_bridge.c). Rust checks every update before the first write. A dense packed or named array can supply empty defaults directly when the cursor and numeric append position agree with a newly constructed map. Later changes use PHP copy-on-write. Other eligible arrays receive ordered writes by key, preserving existing key positions and numeric indexes.

Only the original Route methods can write the two private fields through this helper. The bridge checks the active method and class and clears its cached offsets at each request boundary. A subclass can still override `addDefaults()` and `addOptions()`, including for empty updates. Input references, typed reference targets, sparse storage and possible destructor callbacks keep the PHP loop. When clearing a compiled route, its destructor can see the add method and its local variables. Direct calls to the helper outside a Route method return false.

[38 additional cases](tests/RouteValuesTest.php) make 284 assertions. The first prototype to bypass the add methods during resets changed two destructor backtraces. Both cases now pass. An isolated build that suppressed eligible writes broke six original Route tests and 27 new cases. PHP 8.5.6 and a PHP 8.5.14 debug build passed the 1,709 original Routing cases and the new tests with and without OPcache preload.

The pinned PHP sources, current PHP adapters and native build agreed on 23,104 combinations per CLI and FPM mode. The comparison covered key order, references, clones, internal cursors and append positions. Each FPM worker handled 64 requests with 361 combinations per request and 128 checks that cyclic values were collected. CLI modes included OPcache off, tracing JIT and preload.

The [benchmark](benchmarks/route-values.php) measures bulk setters, additions and construction on six input shapes. The wide case has 32 named values. The table gives median nanoseconds per call across 15 alternating rounds on macOS arm64 with PHP 8.5.6 and OPcache. Each round uses 28,000 calls per case and 7,000 for wide inputs.

| Operation | PHP | Native | PHP preloaded | Native preloaded |
| --- | ---: | ---: | ---: | ---: |
| set defaults empty | 71.5 | 44.4 | 76.8 | 43.9 |
| add defaults empty | 38.7 | 34.8 | 40.3 | 34.6 |
| set options empty | 74.0 | 41.0 | 73.4 | 40.8 |
| add options empty | 37.1 | 32.2 | 37.0 | 32.3 |
| construct empty | 608.7 | 475.0 | 621.2 | 453.5 |
| set defaults single | 108.0 | 54.5 | 115.2 | 52.4 |
| add defaults single | 60.9 | 52.3 | 61.9 | 52.0 |
| set options single | 115.8 | 71.6 | 118.0 | 73.7 |
| add options single | 58.1 | 53.4 | 58.1 | 56.3 |
| construct single | 700.5 | 494.8 | 706.4 | 512.3 |
| set defaults named | 188.1 | 53.2 | 186.0 | 53.2 |
| add defaults named | 123.0 | 61.2 | 122.0 | 62.0 |
| set options named | 187.0 | 101.5 | 182.8 | 99.3 |
| add options named | 119.7 | 78.5 | 120.3 | 80.9 |
| construct named | 844.5 | 557.9 | 869.4 | 559.6 |
| set defaults mixed | 201.3 | 102.1 | 201.9 | 108.3 |
| add defaults mixed | 125.0 | 82.3 | 127.8 | 87.8 |
| set options mixed | 187.9 | 103.9 | 188.1 | 106.3 |
| add options mixed | 118.7 | 80.8 | 124.1 | 84.7 |
| construct mixed | 878.4 | 594.8 | 870.9 | 608.6 |
| set defaults packed | 191.1 | 52.2 | 195.0 | 53.0 |
| add defaults packed | 123.0 | 57.8 | 124.8 | 58.9 |
| set options packed | 183.0 | 89.7 | 191.0 | 90.9 |
| add options packed | 129.4 | 76.4 | 129.7 | 78.2 |
| construct packed | 870.2 | 529.8 | 861.1 | 537.2 |
| set defaults wide | 1124.4 | 77.2 | 1137.5 | 77.1 |
| add defaults wide | 891.2 | 166.5 | 891.7 | 170.6 |
| set options wide | 1202.0 | 541.7 | 1190.5 | 566.3 |
| add options wide | 857.5 | 295.4 | 859.3 | 313.1 |
| construct wide | 2841.0 | 984.1 | 2812.4 | 1052.9 |

The focused comparison found 30 gains out of 30 without preload and 30 with preload. Across 11 rounds, 187 of 187 Routing cases, 30 of 30 preloaded route value cases, 23 of 23 dispatch cases and 4 of 4 controller cases recorded lower native medians. The two complete HTTP runs recorded 730 and 731 gains out of 731 over five and seven rounds.

The empty body exception in `Request::toArray()` measured 470.8 ns with PHP and 473.4 ns with the extension over five rounds. The longer run below reversed that small difference.

The [preceding Linux comparison](https://github.com/taciclei/symfony/actions/runs/50520196815/job/155883868184) measured the three exceptions below. The local repeat covered methods and schemes over 21 rounds of 48,000 calls and the complete HTTP set over seven rounds of 3,600 calls. The respective gain counts were 22 out of 22 and 731 out of 731. Small differences can vary between runs and platforms.

| Operation | Linux PHP (ns) | Linux native (ns) | Local PHP (ns) | Local native (ns) |
| --- | ---: | ---: | ---: | ---: |
| `methods wide` | 131.3 | 133.8 | 129.4 | 123.3 |
| `policyNoDirective` | 52.8 | 61.8 | 50.1 | 41.8 |
| `bodyNoArray` | 544.0 | 544.8 | 486.5 | 465.0 |

## Long methods and schemes

The `methods wide` result on [Linux](https://github.com/taciclei/symfony/actions/runs/50520196815/job/155883868184) prompted a length sweep. Above 256 bytes the extension allocated a temporary vector, converted the bytes and copied the result into a Zend string. From 33 to 256 bytes it used a stack buffer and still copied the result.

For more than 32 bytes Zend now allocates the final string and sets its trailing NUL. Rust writes each converted ASCII byte directly into that fresh allocation. The whole slice is initialized before the string reaches PHP. The small token path and the guards for observable calls are unchanged.

[Fourteen additional cases](tests/RouteLongRuleTest.php) cover the boundaries, every byte value, embedded NULs, binary keys and repeated conversions on shared inputs. Reversing the long method conversion in an isolated build failed 12 new cases and one earlier supplemental rule case both before and after preload. All 1,709 original Routing cases and the 14 new cases passed on PHP 8.5.14 debug with both backends in both modes.

The pinned source, the PHP adapters alone and the extension agreed on 8,192 sequences per configuration. CLI covered OPcache off, enabled, preloaded and two tracing JIT configurations. FPM covered 64 requests of 128 sequences each, with and without preload. The extra forced tracing JIT run passed 1,692 HTTP checks with the extension. Without it, both the pinned and working PHP sources reproduced two property hook count failures in the supplemental ServerBag and HeaderBag checks. The normal suites passed.

### Length measurements

[These cases](benchmarks/route-long-rule.php) use the same mixed-case binary input for each backend. The table gives median nanoseconds per setter call over 15 alternating rounds on macOS arm64 with PHP 8.5.6 and OPcache. Each round starts at 24,000 calls and divides the count by one plus the number of whole 512-byte blocks. PHP is pinned at `42c5c3beed` and the previous extension at `0edf48bef8`.

| Operation | PHP | Previous | Native | PHP preloaded | Previous preloaded | Native preloaded |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| methods bytes 33 | 121.7 | 111.9 | 107.9 | 122.5 | 113.8 | 108.0 |
| schemes bytes 33 | 122.1 | 111.3 | 106.6 | 121.5 | 114.5 | 108.4 |
| methods bytes 63 | 125.3 | 125.5 | 110.6 | 128.4 | 127.4 | 111.2 |
| schemes bytes 63 | 126.0 | 127.2 | 111.2 | 128.3 | 128.5 | 110.6 |
| methods bytes 64 | 121.7 | 111.1 | 104.6 | 123.4 | 113.3 | 106.5 |
| schemes bytes 64 | 121.6 | 111.1 | 105.0 | 123.0 | 112.9 | 107.9 |
| methods bytes 200 | 127.2 | 115.5 | 108.7 | 130.3 | 118.8 | 110.6 |
| schemes bytes 200 | 126.1 | 117.7 | 109.3 | 128.6 | 117.7 | 111.0 |
| methods bytes 255 | 131.5 | 127.6 | 112.1 | 133.4 | 127.0 | 115.2 |
| schemes bytes 255 | 130.6 | 126.0 | 112.7 | 132.9 | 127.7 | 115.4 |
| methods bytes 256 | 126.8 | 117.7 | 109.6 | 128.7 | 121.0 | 110.6 |
| schemes bytes 256 | 126.6 | 119.9 | 110.3 | 127.9 | 121.9 | 110.5 |
| methods bytes 257 | 124.8 | 145.4 | 110.2 | 129.1 | 148.2 | 111.1 |
| schemes bytes 257 | 127.4 | 145.2 | 108.4 | 127.9 | 147.6 | 111.2 |
| methods bytes 1024 | 148.7 | 189.4 | 122.0 | 151.5 | 192.3 | 125.6 |
| schemes bytes 1024 | 147.8 | 187.6 | 124.4 | 150.0 | 192.8 | 127.0 |
| methods bytes 4096 | 261.1 | 352.3 | 207.8 | 273.1 | 366.0 | 213.6 |
| schemes bytes 4096 | 256.4 | 339.6 | 204.0 | 289.6 | 352.7 | 215.8 |
| methods bytes 65536 | 2075.9 | 3848.3 | 1608.0 | 2086.7 | 4011.2 | 1604.4 |
| schemes bytes 65536 | 2050.2 | 3757.6 | 1591.8 | 2119.2 | 3962.8 | 1608.0 |

The new path had lower medians than PHP and the previous extension at all ten sizes in both directions, with and without preload. In the 11-round comparison, `methods wide` measured 129.9 ns in PHP and 112.2 ns with the extension. Lower native medians were recorded on 206 of 207 Routing cases, 23 of 23 EventDispatcher cases and 4 of 4 controller cases. The full HTTP runs recorded 731 and 730 gains out of 731 over five and seven rounds respectively.

The HTTP case `virtual expression` measured 258.3 ns with PHP and 254.9 ns with the extension in the first run, then 251.5 and 254.4 ns in the second. A 21-round repeat of the 30 base cases at 30,000 calls recorded 30 gains. The respective medians for that expression were 247.0 and 246.0 ns, too close to establish a consistent lead.

The first run put `match page` at 1032.5 ns in PHP and 1033.0 ns with the extension. A 21-round repeat of the 44 matcher default and route value cases at 24,000 iterations found lower native medians on all 44, with and without preload. The page case measured 1009.3 and 997.8 ns respectively. The narrow margin on a single option varies between runs.

The [Linux comparison at `0edf48bef8`](https://github.com/taciclei/symfony/actions/runs/50521717673/job/155888596053) reported three exceptions. The local Routing figures below come from the 21-round repeat without preload. The HTTP figures come from a 17-round repeat at `0edf48bef8` that covered 131 cases with lower native medians on all 131. Each comparison is specific to its platform.

| Operation | Linux PHP (ns) | Linux native (ns) | Local PHP (ns) | Local native (ns) |
| --- | ---: | ---: | ---: | ---: |
| `add options single` | 59.0 | 62.6 | 50.0 | 49.4 |
| `bodyForm` | 142.7 | 151.3 | 121.4 | 102.9 |
| `bodyNoArray` | 756.9 | 760.6 | 484.7 | 458.5 |

## Route requirement maps

[Route](../src/Symfony/Component/Routing/Route.php) uses the [Rust map update](src/routing/values.rs) for construction, replacement and merging of requirements. The [anchor parser](src/routing/requirement.rs) checks every string before the first write. The PHP sanitizer still binds each conditional string function on first use. The Zend adapter reads its request-local mask without retaining the PHP variable or changing the bindings.

Plain maps can share an array if order, cursor and numeric append position match PHP. For maps with anchors, Rust applies the same outer-anchor rules as the single setter. Expressions remain PCRE strings. PHP handles localization before merging, resets the map before a replacement and clears the compiled route after success.

An empty expression, a value that needs coercion, a reference or an unbound call returns the whole operation to the PHP loop. This preserves earlier writes if a later entry throws. A failed operation also retains the previous compilation. Subclasses, lazy instances, observers and compiled routes retain the PHP calls, including any destructor that runs when the compilation is released.

[34 new tests](tests/RouteRequirementMapTest.php) make 184 assertions. Suppressing anchor removal for batches in a separate build broke 16 new tests and 10 earlier supplemental requirement tests in each preload mode. PHP 8.5.14 debug passed the 1,709 original cases and the new tests in both modes with both backends. PHP 8.5.6 passed 3,445 supplemental cases with 23,294 assertions per backend.

The pinned source, working PHP code and release extension produced identical results on 8,192 update sequences per CLI configuration and per FPM configuration. CLI covered OPcache off, enabled, preloaded and two tracing JIT configurations. FPM used 64 requests per worker, with 128 sequences and two garbage collection checks per request. A separate set of 64 FPM requests per configuration alternated the point where namespace functions were declared. Returned values, exceptions and call order agreed with PHP.

The extra forced tracing JIT run passed 1,692 HTTP checks with the extension. Without it, pinned PHP reproduced the two property hook count failures in ServerBag and HeaderBag. Working PHP reproduced the ServerBag failure and both failures with preload. The normal suites passed.

### Requirement map measurements

[The benchmark](benchmarks/route-requirement-map.php) checks the stored map after each operation. Medians below are nanoseconds per call over 15 alternating rounds on macOS arm64 with PHP 8.5.6 and OPcache. PHP is pinned at `42c5c3beed` and the previous extension at `46ce14bfa6`. Each round used 24,000 operations, reduced to 3,000 on the 32-entry plain and anchored maps. Other validation tasks were active during these rounds.

| Operation | PHP | Previous | Native | PHP preloaded | Previous preloaded | Native preloaded |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| set empty | 158.7 | 137.4 | 92.8 | 119.0 | 134.7 | 85.6 |
| add empty | 83.4 | 71.3 | 72.1 | 63.2 | 71.2 | 61.4 |
| new empty | 1286.0 | 1006.8 | 1002.2 | 1012.9 | 852.9 | 846.7 |
| set single | 412.4 | 352.6 | 137.9 | 340.2 | 303.0 | 118.1 |
| add single | 300.0 | 241.8 | 149.0 | 256.0 | 206.9 | 125.7 |
| new single | 1376.4 | 1158.5 | 1028.7 | 1245.1 | 1031.7 | 906.0 |
| set anchor | 420.1 | 346.4 | 181.8 | 363.4 | 326.0 | 176.0 |
| add anchor | 282.1 | 275.6 | 164.3 | 273.0 | 236.0 | 150.2 |
| new anchor | 1344.3 | 1254.0 | 1125.9 | 1317.6 | 1057.4 | 965.8 |
| set absolute | 447.1 | 394.8 | 190.8 | 415.9 | 330.9 | 183.3 |
| add absolute | 364.9 | 253.5 | 158.9 | 353.6 | 242.3 | 160.3 |
| new absolute | 1437.3 | 1196.4 | 1135.1 | 1396.3 | 1063.6 | 975.3 |
| set packed | 1053.5 | 1030.8 | 294.4 | 1018.3 | 879.2 | 246.9 |
| add packed | 942.5 | 894.4 | 282.1 | 924.3 | 769.2 | 236.5 |
| new packed | 2114.7 | 1829.6 | 1142.6 | 1960.9 | 1624.9 | 1040.1 |
| set mixed | 887.9 | 791.6 | 331.7 | 883.0 | 666.0 | 281.0 |
| add mixed | 873.4 | 592.0 | 309.2 | 785.2 | 579.6 | 265.5 |
| new mixed | 2113.9 | 1682.5 | 1272.5 | 1862.0 | 1405.7 | 1078.4 |
| set plain | 7536.4 | 5815.1 | 401.8 | 6442.5 | 5091.7 | 341.3 |
| add plain | 6218.3 | 5400.3 | 892.7 | 5875.9 | 4521.5 | 766.4 |
| new plain | 7880.2 | 6971.1 | 1304.6 | 7478.7 | 5870.0 | 1107.7 |
| set wide | 9392.6 | 7280.9 | 2499.9 | 8707.3 | 6140.1 | 2134.3 |
| add wide | 9313.6 | 6810.8 | 2056.8 | 8301.1 | 5770.7 | 1857.4 |
| new wide | 9929.1 | 8279.8 | 3422.5 | 9714.8 | 6970.1 | 2918.4 |

The 24 medians were lower than PHP in both modes. The previous extension was faster on the empty add without preload. The initial 11-round comparison recorded 220 gains across 231 Routing cases, 23 across 23 dispatch cases and 4 across four controller cases. The higher Routing medians were `absent chain 0`, `compile aliases 2`, `capture empty`, `capture numbers`, `capture null`, `capture replace`, `schemes bytes 33`, `methods bytes 63`, `schemes bytes 63`, `methods bytes 64`, `schemes bytes 64`.

The 15-round Routing repeat at 15,000 iterations under heavy host load recorded 200 gains across 231 cases. Among the 24 new cases only the empty add had a higher native median on that run (102.4 ns in PHP and 111.5 ns with the extension). It took less time with the extension in 8 of 15 paired rounds. The exceptions were `new inline`, `host inline`, `require plain`, `require caret`, `require dollar`, `require both`, `schemes keys`, `route chain 0`, `absent chain 0`, `cycle 2`, `compile aliases 2`, `capture empty`, `match page`, `match item`, `slash root`, `slash file`, `trace file`, `slash directory`, `trace directory`, `slash item`, `trace item`, `slash end`, `trace prefix`, `slash many`, `trace many`, `slash wide`, `trace wide`, `add options empty`, `methods bytes 33`, `methods bytes 63`, `add requirements empty`.

The first full HTTP comparison spanned a break of over nine hours in the host clock. It recorded 600 gains across 731 cases, with one PHP sample over 12,000 times its case median. The next comparison recorded 699 of 731 with a native sample over 200 times its case median. Both results are retained as observations under load. The 17-round repeat of 66 cases including status reads and request getters recorded 47 gains. Timing differences on individual calls remain sensitive to host load.

The [Linux comparison at `46ce14bfa6`](https://github.com/taciclei/symfony/actions/runs/50522378742/job/155890701709) recorded lower medians for all 20 long method and scheme workloads. The table compares its five exceptions with the local repeats.

| Operation | Linux PHP (ns) | Linux native (ns) | Local PHP (ns) | Local native (ns) |
| --- | ---: | ---: | ---: | ---: |
| `capture null` | 41.9 | 42.9 | 176.1 | 163.3 |
| `capture replace` | 58.6 | 60.1 | 251.2 | 249.8 |
| `add options single` | 38.0 | 41.3 | 154.4 | 150.4 |
| `statusRead` | 28.7 | 29.9 | 78.7 | 83.7 |
| `readerInheritedUri` | 30.3 | 32.0 | 85.0 | 93.7 |

## Single route values

[Route](../src/Symfony/Component/Routing/Route.php) can replace one named default or option without a second hash lookup. The [Zend bridge](src/zend_bridge.c) locates the existing slot in an unshared, mutable array. [Rust](src/routing/values.rs) checks whether the write can go ahead without PHP reference assignment or a callback. For example, another owner must keep a replaced array alive if it could release an object. Missing keys and shared arrays continue through the existing bulk logic. PHP retains observable assignments, destructor timing and invalidation of compiled routes.

The [matcher](src/routing/defaults.rs) checks for deleted and null entries before following references. It skips integer keys and still reads the current value of a referenced capture. The existing PHP loop handles a destination reference that can change a later capture.

[11 new tests](tests/RouteSingleValueTest.php) make 89 assertions about position, cursor, snapshots, references, destruction and reentry. A separate build with the write and capture paths deliberately broken failed seven of these and five earlier supplemental capture tests, with and without preload. Both backends passed the 1,709 original Routing cases and the new tests under PHP 8.5.14 debug in both modes. PHP 8.5.6 passed 3,456 supplemental cases with 23,383 assertions per backend.

The pinned source, working PHP code and release extension agreed on 23,104 combinations per CLI configuration with OPcache off, enabled, preloaded and in two tracing JIT configurations. FPM ran 64 requests per worker, each checking 361 combinations and two garbage collection outcomes, both before and after preload.

Under forced tracing JIT, the extension passed 1,692 HTTP checks. Pinned PHP reproduced failures in the ServerBag and HeaderBag property hook read counts. Working PHP reproduced the ServerBag failure and both failures with preload. The standard checks passed. On this Mac two initial HTTP runs failed to connect to the fixture servers within their one-second startup window. A local `php-cli.ini` loaded Redis, Memcached and MongoDB for PHPUnit and CLI child processes. The local `php-cli-server.ini` linked to the standard PHP configuration. The test runner's native INI applied to both SAPIs. Server startup measured 0.30 seconds in PHP and 0.34 seconds with the extension. All 154 suites matched between PHP and Rust. The upstream tests and their waits stayed unchanged.

### Single value measurements

[The benchmark](benchmarks/route-single-value.php) alternates two values for the same key and checks the final state. The first run of 15 rounds at 45,000 operations recorded ten lower native medians with OPcache and nine with preload. A boolean option took 212.5 ns with the extension and 209.8 ns in PHP with preload. The table gives the repeat over 21 rounds of 90,000 operations per case on macOS arm64 with PHP 8.5.6. Times are median nanoseconds per operation. PHP is pinned at `42c5c3beed` and the previous extension at `56490b7270`.

| Replacement | PHP | Previous | Native | PHP preloaded | Previous preloaded | Native preloaded |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| default integer | 275.4 | 273.7 | 263.1 | 262.2 | 275.5 | 224.0 |
| option integer | 291.4 | 262.4 | 257.1 | 237.5 | 228.7 | 215.4 |
| default string | 295.2 | 274.4 | 258.7 | 264.2 | 265.1 | 228.5 |
| option string | 281.3 | 245.2 | 246.8 | 248.9 | 233.9 | 222.2 |
| default flag | 286.1 | 272.1 | 252.9 | 270.6 | 263.7 | 241.8 |
| option flag | 256.9 | 264.5 | 240.7 | 278.2 | 236.1 | 214.7 |
| default mixed | 278.8 | 277.5 | 242.8 | 281.2 | 262.7 | 243.9 |
| option mixed | 282.6 | 268.3 | 248.2 | 233.1 | 248.9 | 222.4 |
| default list | 272.9 | 341.8 | 261.8 | 265.8 | 344.5 | 233.4 |
| option list | 266.1 | 322.4 | 225.8 | 261.0 | 313.5 | 215.8 |

The repeat recorded lower native medians than PHP on all ten operations in both configurations. Versus the previous extension, nine improved with OPcache and ten with preload. The ten operations alternate values. A repeated write of the same string gave mixed results. Over 21 rounds of 24,000 iterations, `add options single` took 184.2 ns in PHP and 200.4 ns with the extension. With preload it took 192.8 ns and 144.6 ns respectively. The same 44-case comparison measured 40 gains with OPcache and 44 with preload. The four exceptions without preload were `add defaults empty`, `add options single`, `capture null`, `match page`.

Under concurrent host load the 11-round comparison recorded 219 gains across 241 Routing cases, all 23 dispatch cases and all four controller workloads. The higher Routing medians were `host inline`, `require caret`, `methods lower`, `methods binary`, `schemes wide`, `route chain 0`, `capture empty`, `capture null`, `capture host`, `match page`, `slash root`, `trace file`, `slash directory`, `trace directory`, `slash item`, `add options single`, `construct single`, `methods bytes 63`, `schemes bytes 257`, `methods bytes 1024`, `schemes bytes 4096`, `replace option flag`. Full HTTP comparisons recorded 680 and 704 gains out of 731. Seven cases took longer in both comparisons, namely `early`, `alternating hosts`, `virtual attribute`, `virtual expression`, `createGetMerge`, `methodCached` and `limit ordinary 1`.

A 15-round comparison of 30 standard HTTP cases and 25 body cases recorded 54 gains out of 55. The only exception was `virtual host`. Reading an existing form took 454.5 ns in PHP and 351.7 ns with the extension. These results vary with host load and preload.

The [previous Linux comparison](https://github.com/taciclei/symfony/actions/runs/50581789859/job/156076584463) recorded 230 gains in 231 Routing cases, 23 in 23 dispatch and 730 in 731 HTTP cases. The single option case measured 60.5 ns in PHP and 65.4 ns with the extension. The form case measured 144.1 ns and 149.0 ns respectively. Both remain targets for the Linux comparison.

## Collection imports

[RouteCollection::addCollection()](../src/Symfony/Component/Routing/RouteCollection.php) still asks the source for its ordered routes once. [Rust](src/routing/imports.rs) checks every key, collision and relevant priority before the [Zend bridge](src/zend_bridge.c) writes to the destination. A fresh collection can share the source array when its cursor and next integer key agree. Disjoint additions reserve space once. A merge removes each old route before appending its replacement, so its name moves to the end. The merge also removes obsolete priorities.

For a collision, either the same object stays alive or another array owner must retain the old routes throughout the merge. PHP handles other replacements because a destructor can inspect a partial import and modify the destination. Self-imports, subclasses, lazy collections, numeric keys, holes, references on the inspected slots, conflicting aliases and observed execution also keep the PHP loop. PHP performs the alias and resource steps after releasing the route array. It retains the final route across those callbacks, matching the lifetime of the loop variable.

[16 new cases](tests/RouteImportTest.php) make 71 assertions. Deliberately breaking sharing and priority handling in an isolated build failed six of these and two original RouteCollection cases with and without preload. The PHP reference at `42c5c3beed`, the branch without the extension and the native build agreed on 23,104 combinations in each CLI configuration (OPcache disabled, warm, preloaded, tracing JIT and preloaded tracing JIT). They also agreed over 64 requests per FPM worker in both preload modes, with two lifetime checks per request.

Both backends passed the 1,709 original Routing tests and the new cases under PHP 8.5.14 debug with and without preload. PHP 8.5.6 on macOS arm64 passed 3,472 supplemental cases with 23,454 assertions per backend, plus the component, integration and lifecycle checks. In a separate forced tracing JIT run, the extension passed all 1,692 HTTP checks. Both PHP builds without the extension reproduced a ServerBag property read count failure and some runs also failed the HeaderBag count. The standard runs passed.

### Collection import measurements

The [benchmark](benchmarks/route-import.php) creates a destination and imports one collection or two for disjoint and overlapping names. Each size gives the route count per source. After timing, it checks order, object identity, aliases, resources and priority. The measurements below are medians in ns per destination over 15 rounds with alternating backend order and a budget of 10,000 iterations scaled down for larger collections. PHP uses the pinned reference and the previous extension uses `9ced9a6e20`.

| Import | PHP | Previous | Native | PHP preload | Previous preload | Native preload |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| single 1 | 546.7 | 502.9 | 345.8 | 430.2 | 437.5 | 299.6 |
| disjoint 1 | 886.5 | 956.0 | 704.1 | 747.4 | 746.6 | 607.9 |
| overlap 1 | 908.5 | 969.3 | 748.4 | 736.1 | 771.3 | 620.6 |
| resource 1 | 810.7 | 756.5 | 638.1 | 638.2 | 651.1 | 521.7 |
| alias 1 | 698.3 | 642.6 | 533.5 | 527.4 | 533.4 | 466.8 |
| priority 1 | 908.9 | 689.9 | 614.1 | 663.9 | 595.4 | 491.8 |
| single 4 | 1116.8 | 1015.8 | 376.1 | 856.5 | 855.5 | 320.4 |
| disjoint 4 | 1870.1 | 1940.7 | 886.0 | 1565.0 | 1555.1 | 740.7 |
| overlap 4 | 1846.3 | 1860.0 | 925.4 | 1551.1 | 1589.2 | 778.9 |
| resource 4 | 1306.4 | 1397.6 | 718.1 | 1088.7 | 1094.1 | 548.9 |
| alias 4 | 1159.6 | 1172.9 | 678.9 | 954.7 | 960.1 | 519.6 |
| priority 4 | 1884.9 | 1623.4 | 1047.5 | 1600.7 | 1326.1 | 811.5 |
| single 16 | 3301.0 | 2911.6 | 479.7 | 2455.7 | 2455.0 | 419.9 |
| disjoint 16 | 6726.4 | 5752.5 | 1610.7 | 4948.5 | 4935.3 | 1394.2 |
| overlap 16 | 6439.0 | 6354.0 | 1782.4 | 5160.6 | 5207.8 | 1608.4 |
| resource 16 | 3424.5 | 3199.8 | 760.3 | 2695.1 | 2687.0 | 627.7 |
| alias 16 | 3225.8 | 2979.6 | 881.8 | 2539.6 | 2510.4 | 768.4 |
| priority 16 | 6072.5 | 4542.3 | 2229.4 | 4961.8 | 3873.7 | 1835.8 |
| single 64 | 11143.1 | 11109.5 | 919.0 | 9042.7 | 9251.1 | 770.9 |
| disjoint 64 | 23282.2 | 19949.0 | 4418.7 | 17798.4 | 17728.5 | 3565.4 |
| overlap 64 | 24321.0 | 22740.3 | 5834.5 | 18839.8 | 19056.5 | 4450.5 |
| resource 64 | 12266.2 | 11098.6 | 1294.1 | 9342.1 | 9483.3 | 1050.9 |
| alias 64 | 12511.7 | 11097.2 | 2116.8 | 9272.5 | 9529.8 | 1764.4 |
| priority 64 | 39003.7 | 18456.9 | 7999.6 | 30424.2 | 15163.9 | 6736.2 |
| single 256 | 41458.6 | 40295.9 | 2842.9 | 35077.2 | 35624.2 | 2119.7 |
| disjoint 256 | 84183.0 | 79449.0 | 16061.7 | 70067.3 | 70520.8 | 14067.3 |
| overlap 256 | 89146.1 | 96209.4 | 20006.1 | 74053.7 | 74033.9 | 17890.2 |
| resource 256 | 42005.9 | 44420.9 | 2710.7 | 35013.1 | 35416.1 | 2345.9 |
| alias 256 | 41433.2 | 42510.9 | 5615.6 | 35041.4 | 35209.7 | 5084.1 |
| priority 256 | 186693.4 | 70832.5 | 29074.8 | 165349.1 | 57868.1 | 24151.2 |
| single 1024 | 174079.1 | 181966.9 | 9833.3 | 146576.9 | 149123.9 | 7852.6 |
| disjoint 1024 | 339630.3 | 366045.9 | 76409.2 | 294612.2 | 298486.1 | 58497.9 |
| overlap 1024 | 368517.1 | 397511.7 | 98175.2 | 309372.9 | 307041.7 | 77038.5 |
| resource 1024 | 174607.9 | 186777.8 | 9841.9 | 146790.6 | 141538.5 | 9134.6 |
| alias 1024 | 183919.9 | 195500.0 | 28741.5 | 146731.8 | 148117.5 | 22418.8 |
| priority 1024 | 1128950.9 | 325920.9 | 139600.4 | 903059.8 | 248128.2 | 121005.4 |

The 36 native medians were lower than both comparisons in each mode. For example, a single import of 1,024 routes can share its array. Subsequent writes may have to copy it. These timings cover import only.

Under concurrent load, the 11-round comparison recorded 269 gains across 277 Routing cases, including all 36 imports, 23 across 23 dispatch cases and 4 across four controller cases. The higher Routing medians were `path inline`, `compile aliases 2`, `add options single`, `schemes bytes 33`, `replace default integer`, `replace default string`, `replace default flag`, `replace option list`. Full HTTP measurements recorded 550 gains out of 731 over seven rounds of 4,000 iterations and 638 over eleven rounds of 2,100. The complete performance gate remains open.

The [Linux comparison at 9ced9a6e20](https://github.com/taciclei/symfony/actions/runs/50584197720/job/156083936142) recorded six higher Routing medians and three higher HTTP medians. Locally, all six improved in a 15-round comparison of 50 cases with and without preload. The other cases with higher medians were `absent chain 0`, `capture empty` without preload and `route chain 0` with preload. A 13-round HTTP comparison recorded 89 gains in 91 cases, including all three Linux exceptions. The higher medians were `virtual expression`, `bodyEncoding`. The targeted checks do not establish a gain on Linux.

## Route cache invalidation

The six batch methods on [Route](../src/Symfony/Component/Routing/Route.php) update defaults, options and requirements. The [native entry point](src/zend_bridge.c) only accepts a plain null compilation cache. The [Rust checks](src/routing/values.rs) also exclude updates that could trigger a PHP callback during assignment. After a successful update the cache is still empty and the adapter can skip a second write. PHP continues to clear the cache for compiled routes, references, conversions and observable writes. A destructor can even recompile a route during an update.

[19 new cases](tests/RouteInvalidationTest.php) make 160 assertions. Disabling required invalidation in a separate build failed all 19 and four earlier supplemental cases. The original 61 Route cases still passed in that build, so the new checks cover behavior the original suite missed. The reference, the branch without the extension and the native build agreed on 23,104 combinations of state and updates per CLI configuration (OPcache disabled, warm, preloaded, tracing JIT and preloaded tracing JIT). They agreed over 64 requests per FPM worker in both preload modes, with two cycle checks per request.

PHP 8.5.14 debug passed the 1,709 original Routing cases and 19 new cases in both modes on both backends. PHP 8.5.6 on macOS arm64 passed 3,491 supplemental tests with 23,614 assertions per backend, plus the component, integration and lifecycle checks. An additional forced tracing JIT run passed 1,692 HTTP checks with the extension. In both PHP runs without the extension, the ServerBag read count differed and preload also exposed the HeaderBag count difference. The standard runs passed.

### Cache invalidation measurements

The [single value comparison](benchmarks/route-single-value.php) alternates two values over 21 rounds of 65,000 calls. Columns show median ns per call for PHP at `42c5c3beed`, the extension at `1441056d27` and the updated adapter.

| Value | PHP | Previous | Native | PHP preload | Previous preload | Native preload |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| default integer | 129.76 | 114.81 | 108.55 | 130.58 | 126.63 | 117.50 |
| option integer | 123.37 | 108.71 | 107.15 | 130.49 | 124.50 | 115.05 |
| default string | 131.05 | 119.08 | 104.27 | 137.78 | 129.12 | 117.46 |
| option string | 124.83 | 114.23 | 98.52 | 135.65 | 119.64 | 117.39 |
| default flag | 125.88 | 118.05 | 109.91 | 140.67 | 121.83 | 121.84 |
| option flag | 122.57 | 111.51 | 107.49 | 130.24 | 121.29 | 113.33 |
| default mixed | 138.19 | 113.21 | 112.04 | 139.57 | 125.27 | 117.23 |
| option mixed | 125.65 | 112.43 | 101.46 | 131.62 | 116.02 | 110.63 |
| default list | 124.68 | 118.82 | 106.50 | 138.85 | 122.61 | 123.30 |
| option list | 124.21 | 107.00 | 100.87 | 131.54 | 120.02 | 111.85 |

The ten medians improved against PHP in both modes. All ten improved over the previous adapter with OPcache and eight with preload. The two higher medians with preload were default flag and default list. A separate 15-round comparison of 104 cases recorded 102 gains with OPcache and 101 with preload. The exceptions were `capture replace`, `match page` in the first run and `add defaults empty`, `add options empty`, `route chain 0` in the second.

The complete Routing comparisons under concurrent load recorded 203 gains out of 277 over 11 rounds and 259 over 13 rounds. The other comparisons recorded 23 gains in 23 dispatch cases, 4 in four controller cases and 697 in 731 HTTP cases. Results for small operations varied across runs. The full performance gate remains open.

The [Linux measurements at 1441056d27](https://github.com/taciclei/symfony/actions/runs/50585998426/job/156089526882) recorded 274 gains in 277 Routing cases, all 23 dispatch cases and all 731 HTTP cases. All 36 imports improved. A single import of 1,024 routes measured 62.83 µs in PHP and 7.95 µs with the extension. The higher medians were `host inline`, `route chain 0`, `absent chain 0`.

## Alias imports

[RouteCollection::addCollection()](../src/Symfony/Component/Routing/RouteCollection.php) reads aliases after adding the routes and retains the final alias through resource callbacks. [Rust](src/routing/imports.rs) checks the imported entries, the target table, the opposite table and the priorities before mutation. The [Zend bridge](src/zend_bridge.c) can remove conflicting route or alias names when another owner holds the old table. It clears stale priorities when an alias hides a route. A fresh destination can share an ordered route table even with priorities. The bridge rebuilds priorities in route order so the destination keeps its own insertion order.

The original PHP loops handle references, sparse or numeric input, self-import, subclasses and cases where removal could invoke a destructor. The existing lookup in `get()` is unchanged. Trying to split its lookup into an existence check and a separate read caused additional magic method calls on a subclass with an unset property.

[14 new cases](tests/RouteAliasImportTest.php) make 66 assertions. An isolated implementation that dropped one alias and retained a stale priority failed 12 of these and one earlier import case. All 27 original RouteCollection cases still passed in that broken build. The pinned source at `42c5c3beed`, the branch without the extension and the native build agreed on 23,104 combinations per CLI mode (OPcache disabled, warm, preloaded, tracing JIT and preloaded tracing JIT). They agreed over 64 requests per FPM worker in both preload modes, with two cycle checks per request.

PHP 8.5.14 debug passed the 1,709 original Routing cases and the new tests with and without preload on both backends. PHP 8.5.6 on macOS arm64 passed 3,505 supplemental cases with 23,680 assertions per backend, plus the component, integration and lifecycle checks. An additional forced tracing JIT run passed all 1,692 HTTP checks with the extension. Without it, both the pinned and working PHP sources reproduced the ServerBag and HeaderBag read count differences. The standard runs passed.

### Alias import measurements

The [benchmark](benchmarks/route-alias-import.php) creates a destination and imports one alias table or two collections of the indicated size. The last two scenarios hide a ranked route behind an alias or restore the route over an alias. Each batch checks identity, order and priority. The columns show median ns per destination over 15 rounds with alternating backend order and a budget of 7,500 iterations scaled down for larger collections. PHP uses the pinned reference and the previous extension uses `f06d0556d0`.

| Import | PHP | Previous | Native | PHP preload | Previous preload | Native preload |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| single 1 | 227.8 | 251.4 | 173.5 | 228.1 | 241.6 | 172.2 |
| disjoint 1 | 403.5 | 453.7 | 358.4 | 410.4 | 437.8 | 362.6 |
| overlap 1 | 409.5 | 446.2 | 372.3 | 410.4 | 439.6 | 368.4 |
| hide 1 | 552.2 | 485.2 | 485.5 | 557.2 | 489.9 | 496.1 |
| restore 1 | 551.2 | 570.7 | 466.2 | 552.4 | 545.6 | 471.7 |
| single 4 | 430.9 | 452.5 | 184.0 | 428.1 | 451.5 | 185.2 |
| disjoint 4 | 792.1 | 837.3 | 447.4 | 801.5 | 827.0 | 442.9 |
| overlap 4 | 830.4 | 860.0 | 457.4 | 819.4 | 859.2 | 461.2 |
| hide 4 | 1336.8 | 904.7 | 840.4 | 1348.5 | 896.5 | 824.6 |
| restore 4 | 1270.4 | 1193.1 | 738.0 | 1284.1 | 1176.6 | 735.1 |
| single 16 | 1172.9 | 1213.9 | 238.7 | 1170.3 | 1202.9 | 240.4 |
| disjoint 16 | 2410.2 | 2519.5 | 790.6 | 2427.2 | 2464.2 | 785.3 |
| overlap 16 | 2589.6 | 2643.1 | 911.5 | 2576.1 | 2601.0 | 911.5 |
| hide 16 | 4199.3 | 2518.7 | 1975.6 | 4224.5 | 2496.2 | 1953.3 |
| restore 16 | 4019.6 | 3469.0 | 1659.0 | 4019.8 | 3505.6 | 1699.3 |
| single 64 | 4373.8 | 4365.7 | 433.9 | 4316.3 | 4433.6 | 434.4 |
| disjoint 64 | 8503.6 | 8519.0 | 2038.3 | 8503.7 | 8542.2 | 2043.9 |
| overlap 64 | 9191.3 | 9253.4 | 2540.4 | 9118.1 | 9227.6 | 2521.3 |
| hide 64 | 22884.9 | 9129.5 | 6997.5 | 22705.9 | 9019.6 | 6808.0 |
| restore 64 | 22388.4 | 13340.0 | 5655.3 | 22323.1 | 13290.6 | 5699.4 |
| single 256 | 16661.3 | 16555.6 | 1242.9 | 16700.1 | 16497.5 | 1246.1 |
| disjoint 256 | 33465.1 | 33967.2 | 7994.7 | 32910.6 | 33456.6 | 7918.4 |
| overlap 256 | 36005.0 | 35756.1 | 9763.5 | 36468.7 | 35491.1 | 9494.3 |
| hide 256 | 111924.1 | 33723.6 | 25173.4 | 113359.3 | 33872.2 | 24143.9 |
| restore 256 | 113332.6 | 51035.6 | 20486.8 | 112357.9 | 51339.4 | 20675.6 |
| single 1024 | 69047.4 | 69163.8 | 4686.8 | 69316.1 | 69939.7 | 4704.0 |
| disjoint 1024 | 137330.5 | 140620.7 | 32863.5 | 136518.7 | 136551.7 | 32859.2 |
| overlap 1024 | 151563.2 | 147813.2 | 41879.3 | 144962.6 | 146260.1 | 43494.2 |
| hide 1024 | 609787.4 | 153571.8 | 110405.2 | 598767.2 | 150357.8 | 107919.6 |
| restore 1024 | 590107.8 | 222757.2 | 99001.4 | 599431.0 | 222142.2 | 94847.7 |

The 30 native medians were lower than PHP in both modes. Against the previous extension 29 improved in each mode. Hiding a single ranked route took 485.5 ns versus 485.2 ns previously. The preloaded values were 496.1 and 489.9 ns. A preliminary run without priority sharing had missed PHP on this case. Sharing the ordered table brought it below PHP in both runs.

The full local comparison recorded 305 gains in 307 Routing cases, including all 66 imports, 23 in 23 dispatch cases, all four controller cases and 728 in 731 HTTP cases. The higher medians were `slash root`, `trace root` for Routing and `missingRequestSession`, `localeClone`, `limit ordinary 1` for HTTP. The full performance gate remains open.

The [Linux measurements at f06d0556d0](https://github.com/taciclei/symfony/actions/runs/50596740199/job/156122601563) recorded 276 gains in 277 Routing cases, all 23 dispatch cases and 730 in 731 HTTP cases. The higher medians were `capture replace` and `formatWriteString`. Both cases improved in the local comparison.

## Static prefix selection

[UrlMatcher](../src/Symfony/Component/Routing/Matcher/UrlMatcher.php) and [TraceableUrlMatcher](../src/Symfony/Component/Routing/Matcher/TraceableUrlMatcher.php) still compile each candidate and read its methods even when the path cannot match. [Rust](src/routing/matcher.rs) trims trailing slash bytes from the prefix and compares the remaining bytes without allocating a new string. An empty prefix always passes. A matching prefix allows the candidate to reach the original PCRE check.

[Zend](src/zend_bridge.c) remembers the private property offset for the exact CompiledRoute class for one request. It reads the current string each time. Subclasses, lazy objects, references, uninitialized properties, observers and custom executors use PHP. The first call binds `rtrim` in the matcher namespace. Until a nonempty prefix also binds `str_starts_with`, the native helper can only accept an empty trimmed prefix. It returns null for other inputs so PHP makes the first call. [Seven integration scenarios](integration/route-prefix.php) check the order of those calls and the selected route in both matchers, including an override installed after matching the root.

[14 new cases](tests/RoutePrefixTest.php) make 83 assertions. An isolated implementation that accepted rejected prefixes failed five of them while all 132 original UrlMatcher cases and 24 existing slash cases still passed. PHP 8.5.14 debug passed the 1,709 original Routing cases and the new cases on both backends with and without preload. PHP 8.5.6 on macOS arm64 passed 3,519 supplemental cases with 23,763 assertions per backend.

The pinned PHP sources, current PHP adapters and extension agreed on 23,104 combinations of prefixes, paths, methods and competing routes in each CLI and FPM mode. Each FPM worker handled 64 requests with 128 object lifetime checks. The CLI comparison included OPcache off and tracing JIT. With tracing JIT forced on, the extension passed 1,692 HTTP checks. Both PHP runs without the extension reproduced two differences in header and server bag property read counts. Both passed in the standard configuration.

### Static prefix measurements

The [benchmark](benchmarks/route-prefix.php) calls `match()` and `getTraces()` after compiling the routes. The number in each row counts disjoint candidates before the selected route. These are median nanoseconds per call across 15 alternating rounds on macOS arm64 with PHP 8.5.6. Each round has an 8,500 iteration budget, scaled by collection size and halved for tracing. The previous build is `459a63e148`.

| Operation | PHP | Previous | Native | PHP preload | Previous preload | Native preload |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| match 1 | 1414.4 | 1307.2 | 1272.9 | 1369.0 | 1300.6 | 1265.3 |
| trace 1 | 1687.9 | 1597.9 | 1562.1 | 1652.6 | 1589.2 | 1566.3 |
| match 8 | 2264.3 | 2194.4 | 1972.0 | 2231.4 | 2190.9 | 1976.4 |
| trace 8 | 3522.6 | 3503.9 | 3316.1 | 3528.4 | 3446.0 | 3275.0 |
| match 64 | 8796.5 | 8817.1 | 7404.9 | 8896.3 | 8878.5 | 7311.6 |
| trace 64 | 18657.9 | 18478.3 | 16886.9 | 18162.1 | 18259.3 | 16901.4 |
| match 256 | 32217.5 | 32473.8 | 25988.3 | 31960.9 | 33012.0 | 25643.9 |
| trace 256 | 70586.5 | 69580.2 | 63961.5 | 69996.2 | 68777.2 | 63642.0 |
| match 1024 | 128303.0 | 127460.8 | 101507.6 | 125871.2 | 129017.7 | 101633.8 |
| trace 1024 | 279335.9 | 279661.4 | 257119.8 | 275981.8 | 278541.7 | 258411.5 |

All ten new cases improved over PHP and over the previous extension with and without preload. Including the 18 existing slash scenarios, 27 of 28 beat PHP with OPcache and all 28 did with preload. The exception was tracing the root at 1172.1 ns against 1165.4 ns.

The full local comparison recorded 316 gains in 317 Routing cases, all 23 dispatch and four controller cases and 728 gains in 731 HTTP cases. The higher medians were `slash root` for Routing and `bodyNoArray`, `limit override 2`, `limit override 4` for HTTP. A 15-round comparison of 66 cases including the request limiters improved on PHP in all 66.

The [Linux measurements at 459a63e148](https://github.com/taciclei/symfony/actions/runs/50597442227/job/156124840995) recorded 306 gains in 307 Routing cases, all 23 dispatch cases and 730 gains in 731 HTTP cases. All 66 import cases improved. The local 21-round repeat below covers the two higher Linux medians, both root cases and the empty-body exception. The table gives median nanoseconds per operation.

| Case | PHP | Native | PHP preload | Native preload |
| --- | ---: | ---: | ---: | ---: |
| `capture null` | 61.5 | 54.2 | 58.3 | 54.1 |
| `slash root` | 1125.1 | 1126.2 | 1024.4 | 1007.6 |
| `trace root` | 1275.7 | 1281.3 | 1172.9 | 1159.2 |
| `bodyForm` | 125.4 | 112.1 | 123.3 | 138.1 |
| `bodyNoArray` | 539.3 | 509.0 | 505.5 | 484.9 |

Root matching remains sensitive to repeated preparation of the same regular expression. Reading form parameters was slower with preload in all 21 rounds. The performance gate remains open.

## Prepared route expressions

The two URL matchers continue to call `getRegex()` for every surviving candidate. [Rust](src/routing/matcher.rs) looks up the exact compiler output, including modifiers and binary bytes. On a miss it locates the last dollar byte and decides whether to retain the prepared expression and slash flag. [Zend](src/zend_bridge.c) stores up to 32 pairs for input patterns of at most 512 bytes and clears them at the request boundary. Longer patterns and misses after the table fills still use the same Rust scan. The table contains only strings, arrays and booleans. PHP writes to a returned array separate it from the stored pair.

The original PCRE call still runs for every candidate. A different path, parameter value, host, method or compiler result can change the match. Missing or initial anchors, custom string functions and observed execution retain the existing fallback.

[13 new cases](tests/RouteExpressionTest.php) make 1,195 assertions. They cover changes to a returned array, references, the two size limits and a custom compiler that changes output on a single compiled object. An isolated lookup that always returned the first stored pair on a hit broke 11 new cases, 21 slash cases and 32 original UrlMatcher cases with and without preload. PHP 8.5.14 debug passed the 1,709 original Routing cases and the new tests in both configurations and on both backends. PHP 8.5.6 on macOS arm64 passed 3,532 supplemental cases with 24,958 assertions per backend.

The pinned PHP sources, current PHP adapters and extension agreed on 23,104 combinations per CLI and FPM mode. Each worker served 64 requests with 128 object lifetime checks. The CLI comparison included OPcache off and tracing JIT. A separate process exercised 1,024 warmup operations and then 131,072 more, changing the result between reads. After warmup, `memory_get_usage()` showed zero net growth in both release and debug builds with and without preload.

### Expression measurements

The [benchmark](benchmarks/route-expression.php) rotates through 1, 8, 32 or 64 independent matchers. The wide case cycles through eight paths longer than the storage limit. Each match and trace is checked. The last four rows repeat the [slash benchmark](benchmarks/route-slash.php) for the root and 16 rejected requirements before the selected route. Values are median nanoseconds per operation over 15 alternating rounds with a budget of 7,800 iterations on macOS arm64 with PHP 8.5.6. The previous build is `9f88b878fa`.

| Operation | PHP | Previous | Native | PHP preload | Previous preload | Native preload |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| match 1 | 1297.3 | 1209.6 | 1192.4 | 1278.7 | 1222.9 | 1168.8 |
| trace 1 | 1487.4 | 1423.4 | 1331.9 | 1469.0 | 1371.8 | 1326.0 |
| match 8 | 1425.0 | 1356.3 | 1323.2 | 1418.9 | 1339.0 | 1301.3 |
| trace 8 | 1650.6 | 1530.6 | 1520.6 | 1616.9 | 1542.1 | 1486.3 |
| match 32 | 1468.1 | 1385.2 | 1348.2 | 1457.9 | 1422.8 | 1327.6 |
| trace 32 | 1657.8 | 1580.0 | 1531.2 | 1621.9 | 1583.7 | 1537.4 |
| match 64 | 1471.3 | 1407.1 | 1388.7 | 1462.7 | 1377.7 | 1365.5 |
| trace 64 | 1635.9 | 1633.3 | 1594.2 | 1664.2 | 1585.3 | 1577.1 |
| match wide | 2895.7 | 2817.8 | 2787.3 | 2900.4 | 2832.5 | 2816.5 |
| trace wide | 3061.1 | 3050.0 | 3005.2 | 3138.8 | 3101.4 | 2991.5 |
| slash root | 1023.2 | 1009.2 | 989.7 | 1030.2 | 1016.6 | 983.8 |
| trace root | 1160.5 | 1137.9 | 1137.3 | 1179.2 | 1170.4 | 1122.8 |
| slash many | 6063.7 | 5317.8 | 4573.5 | 5891.2 | 5450.8 | 4546.9 |
| trace many | 109332.2 | 101401.7 | 100392.6 | 112151.2 | 100880.8 | 101593.9 |

The ten new cases improved over PHP and over the previous extension in both modes. All 38 focused matcher cases improved over PHP. Against the previous build, 35 improved without preload and 36 with preload. The earlier build was faster on `prefix match 64` in both runs, `prefix match 256` and `prefix trace 1024` without preload and `trace many` with preload.

The full local comparison recorded gains in all 327 Routing, 23 dispatch and four controller cases and 731 of 731 HTTP cases. The [Linux comparison at 9f88b878fa](https://github.com/taciclei/symfony/actions/runs/50598518165/job/156128148796) recorded gains in all 317 Routing, 23 dispatch and 731 HTTP cases, including all ten new prefix cases. The remaining matching and generation paths keep the component gate open.

## HTTP method selection

[UrlMatcher](../src/Symfony/Component/Routing/Matcher/UrlMatcher.php) and [TraceableUrlMatcher](../src/Symfony/Component/Routing/Matcher/TraceableUrlMatcher.php) ask [Rust](src/routing/matcher.rs) to check a candidate's methods after the existing path, host, condition, trailing slash and scheme checks. A HEAD request accepts GET or HEAD. GET cannot select a HEAD-only route. Other methods require an exact byte match. Empty method lists allow every request.

The adapter borrows a dense list for one scan. References are read at comparison time and only strings can match. PHP handles sparse or named arrays, a replaced `in_array` and observed calls. It still calls overridden getters, records traces and accumulates the allowed methods for a 405 in the same order. The compiled matcher already uses keyed lookups. Its PHP code is unchanged.

[15 additional cases](tests/RouteMethodMatchTest.php) make 95 assertions per backend, including static and dynamic compiled routes, changes of request method and the distinct array keys produced by the compiled and regular 405 paths. Removing the GET alternative for HEAD in an isolated build broke five new cases and one original UrlMatcher case with and without preload. All 1,709 upstream Routing tests and the new tests passed on PHP 8.5.14 debug in both modes. PHP 8.5.6 passed 3,557 supplemental tests with 25,119 assertions per backend.

Pinned PHP, the current PHP adapters and Rust agreed on 23,104 combinations per CLI and FPM mode. Each FPM worker served 64 requests with 128 object lifetime checks. CLI also covered OPcache off and tracing JIT. Replacing the global `in_array` in a separate process preserved the call sequence and route selection. After 1,024 warmup operations, 131,072 further reference changes and object lifetime checks showed zero net growth in `memory_get_usage()` in release and debug builds with and without preload.

### Method measurements

The [benchmark](benchmarks/route-method-match.php) matches or traces a request after 0, 1, 8 or 32 rejected candidates. Each rejected route lists four methods. The final route accepts HEAD through GET. The table shows median nanoseconds per operation on macOS arm64 with PHP 8.5.6 across 15 alternating rounds, scaling a budget of 7,800 iterations by the candidate count. The previous build is `5505de44b5`. The two root rows come from the [slash benchmark](benchmarks/route-slash.php).

| Operation | PHP | Previous | Native | PHP preload | Previous preload | Native preload |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `method match GET 0` | 1,258.2 | 1,131.6 | 1,121.5 | 1,260.5 | 1,143.1 | 1,137.6 |
| `method match HEAD 0` | 1,243.4 | 1,108.7 | 1,114.9 | 1,265.9 | 1,115.2 | 1,145.8 |
| `method trace HEAD 1` | 2,532.8 | 2,245.2 | 2,190.4 | 2,494.8 | 2,245.1 | 2,231.1 |
| `method match PATCH 8` | 8,281.4 | 7,120.2 | 6,833.4 | 8,312.1 | 7,115.7 | 6,992.9 |
| `method match PROPFIND 32` | 32,221.8 | 27,331.4 | 26,844.5 | 32,204.3 | 27,438.7 | 26,516.1 |
| `method trace GET 32` | 39,624.6 | 35,198.6 | 34,084.0 | 39,913.8 | 34,757.1 | 35,344.1 |
| `method trace HEAD 32` | 39,297.5 | 34,794.7 | 34,201.1 | 39,370.1 | 34,872.9 | 34,916.7 |
| `slash root` | 1,027.1 | 990.4 | 979.4 | 1,013.2 | 992.7 | 980.8 |
| `trace root` | 1,150.4 | 1,120.3 | 1,106.1 | 1,167.6 | 1,138.3 | 1,109.6 |

All 32 method cases and all 70 focused comparisons had lower native medians than PHP in both modes. The median change across eight operations against the previous extension was +0.4% without preload and +1.2% with preload when the first route matched. With 32 rejections the changes were -2.8% and -1.8% respectively.

The full local run recorded gains in 357 of 359 Routing cases, all 23 dispatch and four controller cases and 727 of 731 HTTP cases. Routing had higher native medians on `slash root`, `trace root`. HttpFoundation had higher native medians on `missingEmptySession`, `matchOverride`, `matchOverrideMiss`, `limit override 2`. The root pairs in that run were 1,123.3 / 1,132.1 ns for matching and 1,204.6 / 1,243.6 ns for tracing, PHP first. A repeat of all 50 slash and method cases over 25 rounds with a budget of 18,500 iterations measured 1,160.4 / 1,124.6 and 1,315.2 / 1,307.6 ns without preload and 1,006.0 / 970.3 and 1,146.9 / 1,107.5 ns with preload. All 50 cases improved over PHP in both repeats. The wider HTTP rerun covered all 100 cases in the basic, session dispatch, matcher read and request limiter groups. All 100 had lower native medians across 19 rounds of 12,500 iterations.

The [Linux comparison at 5505de44b5](https://github.com/taciclei/symfony/actions/runs/50600063032/job/156132974371) recorded gains in 322 of 327 Routing cases, all 23 dispatch cases and 729 of 731 HTTP cases. Routing had higher native medians on `route chain 0`, `absent chain 0`, `compile aliases 2`, `capture null`, `capture replace`. HttpFoundation had higher native medians on `bodyForm`, `mimeUnknown`. Scheme and host selection and URL generation remain open.

## Scheme selection

[Route::hasScheme()](../src/Symfony/Component/Routing/Route.php) checks membership in the route's list. An empty list makes this method return false. Both PHP matchers still accept an unrestricted route before calling the method. [Rust](src/routing/matcher.rs) folds ASCII capitals in the requested scheme only. This distinction matters for values restored from serialized data. The stored entries retain their original bytes, types and references.

The adapter reuses the validated private fields of an ordinary Route. It leaves subclasses, lazy objects, unusual property layouts, sparse or named lists, custom functions and observed calls to PHP. The first call binds PHP's lowercase function. HTTP and HTTPS use fixed-width comparisons. Other names use a byte scan up to 16 bytes, a stack buffer up to 256 bytes and bounded blocks for longer names. The compiled matcher keeps its keyed lookup.

[31 new cases](tests/RouteSchemeMatchTest.php) make 217 assertions per backend. They cover mixed case, binary strings, long queries, changing references, lazy initialization and route overrides. Static and dynamic routes are checked against the three matchers as the context changes. An isolated build comparing short scheme names case-sensitively broke six new cases and one original Route case with and without preload. Both backends passed all 1,709 Routing tests and all 31 new cases on PHP 8.5.14 debug. PHP 8.5.6 passed 3,588 supplemental cases with 25,336 assertions per backend.

The original PHP, current PHP adapters and Rust agreed on 23,104 combinations per CLI and FPM mode. Each FPM worker served 64 requests with 128 object lifetime checks. CLI also covered OPcache off and tracing JIT. Separate processes replaced namespaced `strtolower` or global `in_array` and compared the calls and exceptions. After 1,024 warmup operations, 131,072 further reads with changing references and object lifetime checks showed zero net growth in `memory_get_usage()` in both release and debug builds with and without preload.

### Scheme measurements

The [benchmark](benchmarks/route-scheme-match.php) times seven individual lookups and 24 matching and tracing cases. The trailing number counts candidates rejected by scheme. The table shows median nanoseconds per operation on macOS arm64 with PHP 8.5.6 over 15 alternating rounds. Each round uses 78,000 lookups or a budget of 7,800 matches scaled by candidate count. The previous build is `92b928a1e4`.

| Operation | PHP | Previous | Native | PHP preload | Previous preload | Native preload |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `scheme check hit` | 37.9 | 37.6 | 35.9 | 37.9 | 38.3 | 35.8 |
| `scheme check case` | 46.1 | 45.6 | 37.8 | 46.4 | 49.2 | 37.2 |
| `scheme check http` | 37.5 | 37.5 | 35.9 | 37.7 | 38.2 | 36.2 |
| `scheme check empty` | 34.3 | 34.1 | 32.2 | 35.0 | 35.5 | 31.9 |
| `scheme check late` | 56.2 | 55.7 | 41.9 | 56.9 | 56.8 | 43.3 |
| `scheme check custom` | 51.4 | 50.8 | 39.8 | 51.6 | 52.3 | 40.8 |
| `scheme check wide` | 55.0 | 54.1 | 50.3 | 55.7 | 54.8 | 50.4 |
| `scheme match https 0` | 1,313.7 | 1,146.7 | 1,151.6 | 1,333.0 | 1,173.5 | 1,176.3 |
| `scheme match https 32` | 32,998.1 | 27,505.1 | 27,452.2 | 33,150.1 | 29,140.0 | 27,410.7 |
| `scheme trace wss 8` | 10,596.5 | 9,477.1 | 9,296.5 | 10,729.9 | 9,652.5 | 9,388.2 |

The 31 new cases and all 101 focused matcher comparisons had lower native medians than PHP in both modes. Compared with the previous extension, 23 of the 31 cases improved without preload and 26 with preload. All seven direct lookups improved in both modes.

The full local comparison recorded gains in all 390 Routing, 23 dispatch and four controller cases and 731 of 731 HTTP cases. The [Linux comparison at 92b928a1e4](https://github.com/taciclei/symfony/actions/runs/50601331026/job/156136946451) recorded gains in all 359 Routing, 23 dispatch and 731 HTTP cases. HEAD selection after 32 method rejections took 31.4 µs with the extension and 37.7 µs in PHP. Host selection and URL generation remain open.

## Compiled route selection

The compiled matcher uses two selectors when the path equals its slash-trimmed form, including the root path. Static rows carry a literal host or a PCRE pattern. Rust compares literal hosts in declaration order. It returns the selected defaults or an offset to the first row PHP still needs. Only a prefix of host mismatches can be dropped. A rejected HTTP method can contribute to `Allow` even if a later candidate has a condition or a scheme restriction. The PHP loop sees the first such rejection. A missing or replaced `array_slice` keeps the full scan.

PHP performs the dynamic PCRE match, including its `MARK`. Rust selects a row for that mark and maps numbered host and path captures in order. It preserves the reserved `_route`, ignores absent values and lets the last capture of a repeated name win. Writes use a private copy. If a target is a reference, the bridge discards the partial copy and PHP performs the assignment. Both selectors leave custom layouts, redirects, conditions and scheme restrictions to PHP.

The first host implementation added work on restricted routes. For a static GET hit the median was 312.7 ns against 282.0 ns in PHP. Rust now checks the keyed method map directly. HEAD accepts GET as well as an explicit HEAD. False and zero count as present and null counts as absent. Zend resolves keys that could be converted to integers. All 32 compiled method medians improved over that intermediate implementation in both modes. The extra checks cost time when a route has no method restriction. The earlier host-only prototype was faster on 19 of 20 compiled host cases without preload and on 17 of 20 with preload.

[Host cases](tests/RouteHostMatchTest.php) add 22 tests and 150 assertions. [Compiled methods](tests/RouteCompiledMethodTest.php) add 23 tests and 70 assertions. The original 1,709 Routing tests and 3,421 assertions passed on both backends with regular and preloaded classes, also with a debug PHP build. In isolated builds, reversing host comparison and shifting capture indexes broke 58 original cases. Inverting method selection broke eight originals and 19 new method cases.

The pinned source, local PHP and the release extension agreed on 23,104 combinations in CLI and PHP-FPM, including allowed method order, captures and condition calls. The CLI comparison also ran with OPcache off and with tracing JIT. Each FPM worker served 64 requests and released 128 cycles. After 1,024 warm-up iterations, 131,072 more selection and reference checks produced no net increase in PHP memory on release and debug builds. Under forced tracing JIT the extension passed all 1,702 HTTP checks. Both PHP-only builds reproduced two existing property hook count differences in HeaderBag and ServerBag.

The comparison uses PHP 8.5.6 on macOS arm64, OPcache, alternating fresh processes and 15 rounds. The table shows median nanoseconds per match. The suffix counts preceding rejected candidates.

| Case | PHP | Rust | Preloaded PHP | Preloaded Rust |
| --- | ---: | ---: | ---: | ---: |
| `host compiled host static 0` | 339.5 | 277.7 | 343.6 | 280.1 |
| `host compiled host static 32` | 2,290.7 | 399.0 | 2,494.6 | 416.3 |
| `host compiled vars static 32` | 2,556.5 | 784.2 | 2,718.7 | 823.8 |
| `host compiled mixed static 0` | 626.5 | 604.1 | 633.8 | 636.7 |
| `host compiled vars dynamic 32` | 812.4 | 698.9 | 827.1 | 729.7 |
| `compiled method static GET 0` | 283.3 | 274.9 | 294.2 | 274.0 |
| `compiled method static GET 32` | 2,872.3 | 902.2 | 2,853.1 | 903.7 |
| `compiled method dynamic HEAD 0` | 546.7 | 477.8 | 567.2 | 480.5 |
| `compiled method dynamic HEAD 32` | 3,414.1 | 1,301.8 | 3,611.7 | 1,306.1 |
| `compiled method dynamic POST 8` | 1,296.1 | 648.2 | 1,338.2 | 649.8 |
| `compiled method static PROPFIND 32` | 2,856.7 | 949.0 | 2,897.5 | 942.6 |

Of the 60 host comparisons, 60 were faster than pinned PHP without preload and 59 with preload. All 32 compiled method comparisons were faster in both modes. Across all 193 focused cases, 193 improved without preload and 188 with preload. The slower cases were `host compiled mixed static 0`, `method match GET 0`, `method trace GET 32`, `expression match wide`, `expression trace wide`. Repeating all 193 preloaded comparisons for 19 rounds yielded 193 lower native medians.

The full local run recorded lower medians for all 23 dispatch, four controller and 731 HTTP cases. In Routing, 480 of 482 cases improved. The two exceptions were `host inline` and `match page`. A 21-round repeat of all 37 pattern and default scenarios recorded lower native medians in every case. `host inline` took 760.7 ns in PHP and 733.2 ns with the extension. `match page` took 1,047.4 and 999.2 ns respectively. The [previous Linux comparison](https://github.com/taciclei/symfony/actions/runs/50602169840/job/156139648603) predates the new selectors. The component performance gate remains open.

## Compiled schemes

The compiled matcher checks scheme restrictions before method restrictions. Rust compares the exact normalized scheme from the concrete request context against the keys in the compiled table. A null value is absent. A false or zero value is present. If no eligible route can be returned directly, PHP sees the earliest relevant rejection to determine redirect priority and the allowed methods.

The bridge retains only a request-local class and property offset. It reads no virtual getter and returns no scheme for subclasses, lazy objects, references or uninitialized fields. PHP handles any resulting scheme check. The method is captured before matching starts. A condition can change the scheme used by a later match, while the initial method still applies. PHP calculates the canonical method only when its fallback loop runs.

[19 new cases](tests/RouteCompiledSchemeTest.php) cover these boundaries in 74 assertions. Inverting scheme selection in a separate build broke three original cases and 15 new ones. The original 1,709 Routing tests passed on both backends with and without preload, also on debug PHP. CLI and PHP-FPM agreed on 23,104 combinations across the pinned source, local PHP and the extension. The CLI comparison included tracing JIT and OPcache off. Each FPM worker served 64 requests and released 128 cycles. Repeating 131,072 selections after warm-up produced zero net PHP memory growth on both builds.

The [previous PHPStan job](https://github.com/taciclei/symfony/actions/runs/50604021021/job/156145158836) raised two additional host diagnostics. Guarding the host read with the same flag as its initialization restored the exact four diagnostics from the pinned matcher in a local comparison. The full component, integration, preload and CLI/FPM comparisons ran again with that guard.

On macOS arm64 with PHP 8.5.6 and OPcache the first 15 rounds after this adjustment recorded gains in 112 of 116 host, method and scheme comparisons without preload. The slower cases were `compiled scheme dynamic https 0`, `compiled method static GET 0`, `host match plain static 0`, `host trace plain static 0`. With preload, 116 of 116 improved. The table shows median nanoseconds per match from 19 more rounds with alternating fresh processes. The suffix counts earlier rejected candidates.

| Case | PHP | Rust | Preloaded PHP | Preloaded Rust |
| --- | ---: | ---: | ---: | ---: |
| `compiled scheme static http 0` | 309.4 | 273.0 | 302.3 | 271.4 |
| `compiled scheme static https 0` | 304.3 | 264.5 | 300.6 | 263.2 |
| `compiled scheme static https 32` | 3,143.3 | 871.8 | 3,096.4 | 865.3 |
| `compiled scheme dynamic https 0` | 567.0 | 484.4 | 556.6 | 476.6 |
| `compiled scheme dynamic https 32` | 3,753.0 | 1,068.4 | 3,671.4 | 1,067.2 |
| `compiled scheme dynamic custom 8` | 1,412.9 | 639.4 | 1,399.6 | 634.7 |
| `compiled method static GET 0` | 286.6 | 261.1 | 280.1 | 254.8 |
| `host compiled mixed static 0` | 608.5 | 580.8 | 599.9 | 571.6 |

All 116 cases, including all 24 compiled scheme comparisons, had lower native medians in both modes on the repeat.

All 506 Routing, 23 dispatch and four controller cases improved in the complete local run. Of the 731 HTTP cases, only `bodyNoArray` was slower with the extension. A 19-round repeat of the HTTP body, negotiation, rate limiter and standard URL cases showed lower native medians in all 119 cases. The empty body exception took 485.6 ns in PHP and 464.1 ns with the extension. The [Linux run on 268ebfba79](https://github.com/taciclei/symfony/actions/runs/50604021030/job/156145433369) predates the scheme selector. Its slower Routing cases were `capture null`, `capture replace`, `trace root`, `scheme trace wss 0`, `host compiled vars static 0`, `host compiled mixed static 0`. HTTP recorded higher native medians for `languagesCached`, `limit tie 64`. The performance gate remains open.

## Query strings and fragments

The [byte transformations](src/routing/encoding.rs) use only the Rust standard library. The module takes byte slices and borrows an unchanged value through `Cow`. If a transformation is needed, it reserves space before writing. A failed reservation returns control to the PHP implementation. A separate [adapter](src/routing.rs) reads the PHP string and publishes the result to Zend.

Both URL generators keep the PHP query builder, parameter precedence and context. Rust translates the selected escapes of an already encoded query in one pass. A raw fragment follows different rules. Rust percent-encodes its bytes directly, leaving only the characters allowed by the generator. The uppercase input `%2F` stays `%2F`, the lowercase `%2f` becomes `%252f` and an already nested `%252F` becomes `%25252F`. Plus signs, ampersands and equals signs in values stay encoded.

The first version still paid for a recursive PHP object conversion on short scalar inputs. Rust now inspects the flat parameter list without copying its string keys. Arrays, references, objects, resources and observed calls retain the original walker. PHP binds the three function sites before subsequent calls use the native path. Namespace overrides of `array_walk_recursive`, `strtr` and `rawurlencode` were compared before and after the first query and fragment, with OPcache off, enabled and preloaded.

[16 additional cases](tests/RouteUrlEncodingTest.php) make 653 assertions on both generators. They include every byte value, nested escapes, repeated calls, reference changes, object conversions and cycles. Breaking the slash replacement, hex alphabet and scalar classification in an isolated build failed seven of the 210 original generator cases and seven additional cases. All 1,709 original Routing cases passed with the candidate, including on debug PHP, with and without preload. Local PHPStan reported no errors in either generator on both revisions.

The reference source, local PHP and the release extension agreed on 23,104 combinations of bytes, nested parameters, fragments and reference types. Each combination exercised both generators on two routes. CLI checks included tracing JIT and OPcache off. Each PHP-FPM worker served 64 requests and released 128 cycles. Another 131,072 iterations of the helper checks showed no net increase in PHP memory on either the release or debug build after 1,024 warm-up iterations.

The [comparison](benchmarks/route-url-encoding.php) reports median nanoseconds per generated URL on PHP 8.5.6, macOS arm64 with OPcache. It alternated fresh processes for 15 rounds. The previous column uses `55699d4379`.

| Case | PHP | Previous | Rust | Preloaded PHP | Preloaded previous | Preloaded Rust |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `encoding regular plain query` | 1,271.9 | 1,284.5 | 1,032.5 | 1,262.0 | 1,255.3 | 1,038.2 |
| `encoding regular binary query` | 1,396.5 | 1,419.4 | 1,096.9 | 1,414.5 | 1,392.6 | 1,089.2 |
| `encoding regular mixed fragment` | 1,428.2 | 1,402.3 | 1,057.9 | 1,424.9 | 1,404.0 | 1,054.7 |
| `encoding regular unicode both` | 1,736.3 | 1,708.0 | 1,254.4 | 1,712.3 | 1,719.6 | 1,242.5 |
| `encoding compiled plain fragment` | 1,061.6 | 1,046.6 | 886.0 | 1,039.5 | 1,044.3 | 875.6 |
| `encoding compiled reserved query` | 1,508.3 | 1,437.9 | 1,051.3 | 1,465.7 | 1,457.0 | 1,045.5 |
| `encoding compiled long query` | 4,105.9 | 4,086.0 | 2,380.6 | 4,128.6 | 4,115.1 | 2,380.7 |
| `encoding compiled long fragment` | 4,011.4 | 4,036.9 | 1,548.4 | 4,080.1 | 4,071.9 | 1,600.9 |
| `encoding compiled long both` | 7,275.3 | 7,280.2 | 3,224.3 | 7,451.8 | 7,384.9 | 3,337.3 |

All 36 encoding cases improved over both pinned PHP and the previous extension with and without preload. All 253 focused comparisons improved over pinned PHP in each mode. The full run recorded lower native medians on 541 of 542 Routing cases. The slower case was `absent chain 0`. The other comparisons recorded gains on 23 of 23 dispatch, 4 of 4 controller and 730 of 731 HTTP cases. The slower case was `early`.

The 21-round alias comparison recorded lower native medians on all 26 cases, including `absent chain 0` at 40.4 ns against 41.9 ns for PHP. The 23-round HTTP comparison recorded lower medians on all 30 cases, including `early` at 62.6 ns against 65.2 ns. The separate 17-round body and matcher comparison recorded gains on all 79 cases. The full runs above retain their original results.

The [preceding Linux comparison](https://github.com/taciclei/symfony/actions/runs/50604954747/job/156148445013) recorded higher native medians for `capture replace`, `host compiled vars static 0`, `host compiled mixed static 0` in Routing and `matchMissing`, `bodyForm` in HttpFoundation. It predates the new encoding cases. The component performance gate remains open.

## Compiled host captures

A static path can have a host pattern such as `{tenant}.example.org`. PHP runs PCRE and retains control of conditions, method restrictions and redirects. For the standard compiled matcher, [Rust](src/routing/defaults.rs) can merge the named matches into a copy of the defaults. The result already contains the route name. The matcher avoids inserting it into the PCRE array and calling the protected merger again.

The first successful host match binds the PHP function. A namespaced override of `preg_match`, a subclass, a reserved `_route` capture or a reference that needs a PHP write retains the original call. A [separate comparison](tests/RouteHostCaptureTest.php) exercises rejected candidates, overrides, aliases and subsequent writes. The single-capture path reuses its input only for a fresh destination with the same cursor and numeric append position. For other eligible single entries, Zend writes directly into a private copy after Rust checks the entry.

All 1,709 original cases and 9 additional cases with 38 assertions passed on PHP and Rust, with and without preload, including debug PHP. Breaking the host result and single replacement in an isolated copy failed one original Routing test, six new cases and one existing defaults case. The reference build and the candidate produced the same four diagnostics in a separate two-file PHPStan run.

The pinned source, local PHP and the extension agreed on 23,104 combinations of hosts, routes, defaults, methods, conditions and references. CLI comparisons also covered OPcache off and tracing JIT. Each FPM worker served 64 requests and released 128 object cycles. A separate series compared early and late `preg_match` declarations with OPcache off, enabled and preloaded. The release and debug builds showed zero net PHP memory growth over 131,072 iterations after 1,024 warm-up iterations.

The [host benchmark](benchmarks/route-host-capture.php) compares medians in nanoseconds per operation on PHP 8.5.6, macOS arm64 with OPcache. Each mode alternated fresh processes for 15 rounds. Previous refers to `f4f0ff367e`.

| Case | PHP | Previous | Rust | Preloaded PHP | Preloaded previous | Preloaded Rust |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `capture replace` | 84.1 | 82.1 | 78.9 | 96.0 | 94.0 | 90.6 |
| `host compiled vars static 0` | 615.3 | 588.9 | 575.7 | 731.9 | 703.9 | 692.5 |
| `host compiled mixed static 0` | 611.9 | 597.5 | 568.3 | 743.6 | 710.8 | 692.4 |
| `host capture first replace` | 612.3 | 588.2 | 560.4 | 754.8 | 719.9 | 690.1 |
| `host capture middle mixed` | 635.6 | 582.7 | 565.5 | 764.3 | 729.4 | 659.1 |
| `host capture pair append` | 687.1 | 628.7 | 596.7 | 860.0 | 781.7 | 726.6 |
| `host capture triple replace` | 790.3 | 668.0 | 646.0 | 969.7 | 822.7 | 744.4 |

All 12 host cases improved over both PHP and the preceding extension in both modes. The full local run recorded gains on 552 of 554 Routing cases. The slower cases were `capture empty`, `trace root`. The focused comparisons improved on 279 of 279 without preload and 277 of 279 with preload. The slower cases were `host trace plain static 0`, `expression match wide`. Separate 17-round checks of the four affected groups improved on 102 of 102 without preload and 102 of 102 with preload.

The other full comparisons recorded gains on 23 of 23 dispatch, 4 of 4 controller and 731 of 731 HTTP cases. The [preceding Linux comparison](https://github.com/taciclei/symfony/actions/runs/50606188315/job/156152155358) recorded higher medians on 16 Routing cases, including `capture replace` and `host compiled mixed static 0`, and five HTTP cases. All five HTTP cases improved locally in a separate 17-round run with gains on 140 of 141 cases. The slower case was `virtual attribute`. A further 21-round comparison of that group recorded gains on 30 of 30 cases. The component performance gate remains open.

## Request attributes

The standard and traceable matchers build the request attributes with [Rust](src/routing/defaults.rs) after PHP has bound its PCRE and array functions. Rust starts with a private copy of the defaults. It removes a non-null canonical name, applies named captures in their original order, then adds the route name and any parameter mapping. Replacing an existing entry keeps its position. A mapping declared in a path placeholder can already be present in the defaults.

The first version still built a temporary PHP array before collecting its entries. The current version reads named entries in place. It skips deleted buckets, numbered matches and null captures. A host capture, a custom route or matcher, an observer, a reserved name collision or a write through a reference keeps the original PHP call. No borrowed data survives the call.

[15 additional cases](tests/RouteAttributesTest.php) make 164 assertions on capture order, canonical names, mapping, defaults, aliases, repeated writes and protected extension points. The pinned source and the candidate passed all 1,709 original Routing cases, also on debug PHP and with preload. Writing the wrong route key in an isolated extension caused 142 failures and two errors in the unchanged Routing suite, plus nine failures in the new cases. PHPStan found no errors in either matcher on either revision.

In a separate comparison, 23,104 combinations of paths, hosts, references and mappings agreed across the pinned source, local PHP and the extension. CLI checks included OPcache off and tracing JIT. Each FPM worker served 64 requests and released 128 object cycles. Both matchers retained early and late overrides of `preg_match` and `array_replace`. Another 131,072 iterations of the attribute helper showed no net growth in PHP memory on release or debug builds after 1,024 warm-up iterations.

The [comparison](benchmarks/route-attributes.php) reports median nanoseconds per match or trace on PHP 8.5.6, macOS arm64 with OPcache. Each mode alternated fresh processes for 15 rounds. Previous refers to `e4a2f339c9`.

| Case | PHP | Previous | Rust | Preloaded PHP | Preloaded previous | Preloaded Rust |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `attributes match static plain` | 1,059.5 | 994.1 | 886.2 | 1,065.2 | 998.2 | 889.4 |
| `attributes match single canonical` | 1,259.6 | 1,142.1 | 1,024.7 | 1,268.0 | 1,127.5 | 1,030.9 |
| `attributes trace single mapping` | 1,389.7 | 1,269.6 | 1,195.8 | 1,394.9 | 1,259.6 | 1,187.6 |
| `attributes match pair replace` | 1,297.0 | 1,139.5 | 1,071.5 | 1,296.5 | 1,135.2 | 1,075.8 |
| `attributes trace pair plain` | 1,431.1 | 1,302.4 | 1,192.1 | 1,442.4 | 1,283.8 | 1,185.6 |
| `attributes match many canonical` | 1,593.1 | 1,332.7 | 1,234.0 | 1,590.6 | 1,323.5 | 1,224.2 |
| `attributes trace many replace` | 1,683.7 | 1,434.4 | 1,396.4 | 1,684.2 | 1,425.5 | 1,391.7 |

All 32 attribute cases improved over both the PHP reference and the previous extension, with and without preload. All 311 focused cases were faster than the reference in both modes.

The full local comparisons recorded lower medians across all 586 Routing, 23 dispatch, 4 controller and 731 HTTP cases.

A 21-round comparison of aliases and route patterns also recorded improvements in all 49 cases, including `cycle 2` and `path inline`. The 32 new attribute cases took 11.6 to 23.4 percent less time than the reference in the full run.

The [preceding Linux comparison](https://github.com/taciclei/symfony/actions/runs/50607511578/job/156156440629) recorded lower native medians on 536 of 554 Routing cases, including five of the twelve compiled host captures. It predates the new attribute implementation. The component performance gate remains open.

## Cached host patterns

The [compiled matcher](../src/Symfony/Component/Routing/Matcher/Dumper/CompiledUrlMatcherTrait.php) lets PHP resolve the first host match. Once the standard function is bound, [Rust](src/routing/compiled.rs) can check variable hosts while scanning candidates for an exact static path. The [Zend bridge](src/zend_bridge.c) reuses the pattern only when it is already in PHP's PCRE cache for the active locale. PHP owns the cache, regular expression engine, limits and error state. Each match releases its captures before the call returns.

A match merges the named captures with the defaults. A miss continues to the next candidate. Cache misses, custom matchers, observers, conditions and unsupported rows leave the remaining checks to PHP. Rust remembers the first rejected scheme or method in case PHP needs it for a redirect or an Allow header. Paths without host requirements use a separate three-argument call.

[Ten additional cases](tests/RouteCachedHostTest.php) make 105 assertions on capture order, optional and reserved names, PCRE marks, error state, changing contexts and fallback to dynamic routes. The [integration check](integration/route-host.php) covers namespaced overrides before and after the original call binds. The pinned source and the candidate passed all 1,709 Routing tests with and without preload, including on debug PHP. Returning unmodified defaults in an isolated build caused one failure in the original suite and seven in the added cases.

The results agreed across 7,128 combinations of locales, PCRE limits and hosts. A separate set of 23,104 matches agreed across the reference, local PHP and the extension in CLI and FPM. Each FPM worker served 64 requests and released 128 object cycles. After 1,024 warm-up calls another 131,072 calls showed no net growth in PHP memory on release and debug builds. An isolated PHPStan run reported the same four diagnostics on the reference and candidate.

The [comparison](benchmarks/route-cached-host.php) reports median nanoseconds per match over 15 alternating rounds on PHP 8.5.6 with OPcache on macOS arm64. Previous refers to `d6720376b4`.

| Case | PHP | Previous | Rust | Preloaded PHP | Preloaded previous | Preloaded Rust |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `host compiled vars static 0` | 605.5 | 551.9 | 429.7 | 600.6 | 550.6 | 427.4 |
| `host compiled mixed static 0` | 606.5 | 550.8 | 431.3 | 597.3 | 552.5 | 428.5 |
| `host capture first append` | 607.7 | 560.6 | 434.1 | 600.9 | 557.7 | 448.0 |
| `host capture pair replace` | 676.5 | 593.6 | 464.5 | 671.0 | 585.1 | 463.4 |
| `cached host first 1` | 716.4 | 638.3 | 505.3 | 706.9 | 630.1 | 505.3 |
| `cached host after 32` | 4,018.0 | 3,968.4 | 2,403.8 | 3,986.4 | 3,916.9 | 2,415.5 |
| `cached host fallback 32` | 3,562.7 | 3,591.3 | 2,155.4 | 3,585.0 | 3,584.7 | 2,177.2 |

All twelve new cases improved over the PHP reference and the preceding extension in both modes. The focused run recorded improvements on 323 of 323 cases without preload. With preload, 323 of 323 improved.

The full local comparison recorded gains on 598 of 598 Routing cases. The other comparisons recorded gains on 23 of 23 dispatch, 4 of 4 controller and 731 of 731 HTTP cases.

The [preceding Linux comparison](https://github.com/taciclei/symfony/actions/runs/50608605747/job/156159848962) recorded gains on 575 of 586 Routing and 730 of 731 HTTP cases. All eleven slower Routing cases involved host patterns. They improved locally in both modes. A separate 21-round local comparison of 30 HTTP cases measured 259.7 ns in PHP and 256.2 ns with Rust for `virtual expression`. The component performance gate remains open.

## Generated URL paths

The [regular generator](../src/Symfony/Component/Routing/Generator/UrlGenerator.php) and its [compiled counterpart](../src/Symfony/Component/Routing/Generator/CompiledUrlGenerator.php) use the same [Rust byte encoder](src/routing/encoding.rs). PHP still validates the route parameters and assembles the path. This order matters. A parameter introducing a complete dot segment still fails validation. A literal dot segment in the route itself is escaped.

Rust scans the path once. It preserves the literal characters allowed by the default mapping, keeps an existing uppercase `%2F` escape and encodes a lowercase `%2f` as `%252f`. Only whole `.` and `..` segments change. The input stays borrowed until the first byte requiring a change. The encoder has no dependency on PHP or Zend.

The first scan runs in PHP. Percent encoding and segment splitting each have their own conditional calls. The adapter waits until PHP has resolved the functions for the relevant branch before allowing Rust to skip it. Custom translation maps, subclasses, nonstandard paths, observers and function overrides keep the PHP behavior. The [binding check](integration/route-encoding.php) exercises early and late definitions in six phases with and without preload.

The [15 new cases](tests/RouteGeneratedPathTest.php) make 618 assertions, including every byte, custom maps and both versions of the compiled route table. The original 1,709 Routing tests passed with and without the extension, including on debug PHP and with preload. Returning an incorrect escape in an isolated extension caused two failures in the original suite and nine in the added cases.

A further 23,104 sequences agreed across the reference, local PHP and the extension under CLI and FPM. These included binary input, query parameters, fragments, map changes and all four reference types. Each FPM worker served 64 requests and released 128 object cycles. The helper showed no net growth in PHP memory over 131,072 calls after 1,024 warm-up calls on both release and debug builds. PHPStan reported no issues on either generator.

Two short preloaded paths were initially slower than PHP. The compiled generator now reads a current row without making an array union to supply a deprecation list it already has. It still supplies the missing slot for older tables. Across 15 alternating rounds this reduced the preloaded static median from 601.8 to 546.4 ns and the simple parameter median from 962.0 to 906.3 ns. All 20 path medians improved over the reference in both modes in that comparison.

The [generator comparison](benchmarks/route-generated-path.php) below reports median nanoseconds per URL over 21 alternating rounds on PHP 8.5.6 with OPcache on macOS arm64. Previous refers to `e98daf0aed`.

| Case | PHP | Previous | Rust | Preloaded PHP | Preloaded previous | Preloaded Rust |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `generated path regular static` | 832.8 | 817.8 | 751.8 | 727.5 | 744.2 | 696.1 |
| `generated path regular plain` | 1,220.7 | 1,209.6 | 1,092.5 | 1,114.1 | 1,106.7 | 1,065.4 |
| `generated path regular bytes` | 1,472.8 | 1,356.6 | 1,165.1 | 1,298.3 | 1,295.6 | 1,156.1 |
| `generated path regular mixed` | 1,574.1 | 1,617.0 | 871.6 | 1,505.1 | 1,523.5 | 807.2 |
| `generated path compiled static` | 713.0 | 657.9 | 578.6 | 633.6 | 647.2 | 561.9 |
| `generated path compiled plain` | 988.4 | 1,053.6 | 1,000.7 | 1,010.3 | 1,022.6 | 923.6 |
| `generated path compiled dots` | 1,023.9 | 1,068.5 | 677.2 | 1,004.5 | 972.1 | 675.9 |
| `generated path compiled long` | 11,466.3 | 11,143.6 | 5,754.9 | 10,477.3 | 10,533.9 | 5,155.3 |

Of 20 generated paths, 19 improved over the PHP reference without preload and 20 with preload. All 20 improved over the previous extension in both modes. In the 21-round comparison without preload, the simple compiled path took 1,000.7 ns with Rust and 988.4 ns in PHP. The full local run recorded gains in 616 of 618 Routing cases including all 20 new cases. The slower cases were `host inline`, `match page`.

A 25-round repeat of 57 cases recorded gains in 57 without preload and 57 with preload. Without preload, `host inline` took 740.5 ns in PHP and 708.8 ns with Rust, `match page` took 1,009.3 ns in PHP and 996.3 ns with Rust and `generated path compiled plain` took 940.3 ns in PHP and 877.8 ns with Rust.

All 23 dispatch and four controller medians improved. The initial seven-round HTTP run recorded gains in 722 of 731 cases. An eleven-round repeat recorded gains in 731 of 731. The [preceding Linux comparison](https://github.com/taciclei/symfony/actions/runs/50609706090/job/156163326291) recorded gains on all 598 Routing cases and 730 of 731 HTTP cases. Its slower case, `bodyForm`, took 122.0 ns in PHP and 103.9 ns with Rust over 21 local rounds. These results depend on the machine and workload. The component performance gate remains open.

## Localized URL generation

The [regular](../src/Symfony/Component/Routing/Generator/UrlGenerator.php) and [compiled](../src/Symfony/Component/Routing/Generator/CompiledUrlGenerator.php) generators ask [Rust](src/routing/localized.rs) to check one locale at a time. With `fr_CA_extra`, Symfony tries the whole suffix, then `fr`. The two PHP loops still own their respective calls to `strstr`. They preserve function overrides and conversion of non-string values.

Rust assembles the dotted key in a 128-byte buffer and reserves space for longer names as needed. It compares the bytes of the canonical name in the current route or compiled row. The result is a route object or a compiled key on success, `false` on a miss and `null` when PHP needs to perform the lookup. No route or default is cached across calls.

The initial prototype repeated a lookup for aliases. The [bridge](src/zend_bridge.c) now records when the original `RouteCollection::get()` method has selected the builtin search for this request. Rust can then follow an ordinary direct alias and accept a matching locale. Deprecated aliases, cycles, chains, lazy objects and custom accessors continue through PHP. The [integration check](integration/route-locale.php) covers six binding orders for `strstr` and `array_search` with and without preload.

All 1,709 original Routing tests and the [15 new cases](tests/RouteLocalizedGenerationTest.php) passed with both backends, including on debug PHP and with preload. The new cases make 138 assertions. Inverting the canonical name comparison in an isolated extension caused eight errors and two failures in the original suite and one error and ten failures in the new cases.

The PHP reference, local PHP and the extension agreed on 23,104 sequences under CLI and FPM. These covered binary keys, changing locales, missing names, aliases, defaults and all four reference types. Each FPM worker served 64 requests and released 128 object cycles. After 1,024 warm-up iterations, another 131,072 iterations showed no net growth in PHP memory on release and debug builds. PHPStan reported no issues on either generator.

The [benchmark](benchmarks/route-localized-generation.php) measures ten cases for each generator at three collection sizes. The table shows medians in nanoseconds at size 16 over 15 rounds of 5,700 calls on macOS arm64 with PHP 8.5.6 and OPcache. Previous refers to `0de6532b57`.

| Case | PHP | Previous | Rust | Preloaded PHP | Preloaded previous | Preloaded Rust |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `localized regular base 16` | 736.3 | 723.3 | 728.4 | 712.7 | 706.5 | 706.7 |
| `localized regular exact 16` | 848.8 | 828.7 | 779.1 | 834.4 | 824.7 | 784.9 |
| `localized regular parent 16` | 950.7 | 923.7 | 861.8 | 928.9 | 927.6 | 849.1 |
| `localized regular other 16` | 932.3 | 891.7 | 804.0 | 900.1 | 875.0 | 815.0 |
| `localized regular alias 16` | 1,036.8 | 995.7 | 801.2 | 1,021.8 | 966.4 | 808.7 |
| `localized regular alias parent 16` | 1,134.0 | 1,092.1 | 879.6 | 1,119.3 | 1,082.8 | 882.5 |
| `localized compiled base 16` | 641.3 | 586.5 | 582.8 | 631.5 | 580.7 | 592.5 |
| `localized compiled exact 16` | 784.6 | 725.4 | 721.0 | 772.5 | 729.9 | 721.1 |
| `localized compiled parent 16` | 863.4 | 801.0 | 785.0 | 854.2 | 819.5 | 792.9 |
| `localized compiled other 16` | 713.2 | 651.8 | 656.8 | 702.2 | 657.2 | 666.5 |
| `localized compiled alias 16` | 779.4 | 719.8 | 707.5 | 769.1 | 724.0 | 714.6 |
| `localized compiled alias parent 16` | 850.1 | 797.8 | 783.7 | 842.8 | 808.8 | 792.6 |

The full eleven-round local run recorded gains in all 678 Routing cases. In a separate comparison, all 54 cases with a locale improved both with and without preload. Two controls with no locale were slower with preload at sizes 1 and 512. A 25-round repeat of 117 cases recorded gains in 116 without preload and 117 with preload. The remaining control at size 16 took 746.2 ns in PHP and 754.4 ns with Rust without preload. These small differences vary across runs.

All 23 dispatch and four controller medians improved. The seven-round HTTP run recorded gains in 731 of 731 cases. The [previous Linux run](https://github.com/taciclei/symfony/actions/runs/50611286921/job/156168288817) recorded gains in 615 of 618 Routing, 23 of 23 dispatch and 729 of 731 HTTP cases. In a 21-round local comparison, `bodyForm` took 122.7 ns in PHP and 105.4 ns with Rust and `bodyNoArray` took 499.3 ns in PHP and 479.6 ns with Rust. The component performance gate remains open.

## Generation parameters

Both URL generators use the [same PHP method](../src/Symfony/Component/Routing/Generator/UrlGenerator.php) to prepare parameters. [Rust](src/routing/generation.rs) recognizes a single plain text token and checks whether each supplied key belongs to a distinct route variable. A fixed path still reads the request context. Temporary objects returned by the context must stay alive until generation ends.

For up to 16 variable names, Rust tracks which PHP array entries it has seen. A duplicate cannot hide an extra query key. The result is `true` for complete coverage, an integer index when one variable is missing, or `null` to keep the original PHP operations. Explicit parameters take precedence over context values and defaults. The original missing-parameter exception and route constraints still apply. References, larger lists, extra keys and values requiring conversions retain the PHP path.

The [binding check](integration/route-generation.php) exercises seven ways of entering the method. A failed requirement can prevent the second `array_diff_key` call from running. Without OPcache, a function defined after the failure can still intercept that call. The adapter now waits for both calls to run before reusing the builtin behavior. The call traces matched with OPcache disabled, enabled and preloaded.

All 1,709 original Routing cases and the [17 additional cases](tests/RouteGenerationParametersTest.php) passed with both backends, including on debug PHP and with preload. The additional cases make 180 assertions. An isolated build that incorrectly accepted extra keys caused four failures in the original suite and two in the new cases. During the first preloaded integration run, the PHP backend failed the concurrent container rebuild check in HttpKernel. The complete preload stage passed on both backends on repeat.

The reference, local PHP and the extension agreed on 23,104 sequences under CLI and FPM, covering zero through 18 path variables, hosts, input order, defaults, context changes and references. Each FPM worker served 64 requests and released 128 object cycles. After 1,024 warm-up iterations, another 131,072 iterations showed no net growth in PHP memory on release and debug builds. PHPStan reported no issues on either generator.

The [benchmark](benchmarks/route-generation-parameters.php) measures 16 cases for each generator. The table shows medians in nanoseconds over 15 rounds of 5,700 calls on macOS arm64 with PHP 8.5.6 and OPcache. Previous refers to `abe8de730a`.

| Case | PHP | Previous | Rust | Preloaded PHP | Preloaded previous | Preloaded Rust |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `parameters regular fixed` | 720.5 | 706.8 | 643.4 | 693.0 | 679.3 | 651.2 |
| `parameters regular one` | 1,093.0 | 1,069.3 | 991.5 | 1,059.9 | 1,045.0 | 982.0 |
| `parameters regular context` | 1,043.6 | 1,018.5 | 955.8 | 1,030.2 | 1,015.6 | 950.7 |
| `parameters regular partial` | 1,198.1 | 1,181.8 | 1,140.8 | 1,186.9 | 1,147.0 | 1,224.5 |
| `parameters regular reverse` | 1,382.9 | 1,365.4 | 1,263.5 | 1,376.4 | 1,338.1 | 1,254.6 |
| `parameters regular eight` | 2,809.4 | 2,764.9 | 2,596.9 | 2,776.3 | 2,725.9 | 2,621.3 |
| `parameters regular extra` | 1,839.2 | 1,346.1 | 1,409.1 | 1,821.3 | 1,315.9 | 1,380.3 |
| `parameters compiled fixed` | 612.8 | 568.4 | 504.5 | 607.0 | 568.1 | 525.5 |
| `parameters compiled one` | 973.5 | 923.7 | 853.7 | 978.5 | 920.0 | 861.6 |
| `parameters compiled context` | 935.9 | 881.7 | 814.7 | 941.8 | 882.8 | 834.9 |
| `parameters compiled partial` | 1,088.6 | 1,027.4 | 980.9 | 1,110.2 | 1,038.6 | 1,000.6 |
| `parameters compiled reverse` | 1,268.4 | 1,211.8 | 1,108.1 | 1,283.4 | 1,224.5 | 1,151.3 |
| `parameters compiled eight` | 2,673.5 | 2,630.1 | 2,431.4 | 2,677.7 | 2,580.1 | 2,503.8 |
| `parameters compiled extra` | 1,412.6 | 1,189.0 | 1,246.1 | 1,404.0 | 1,190.8 | 1,272.9 |

The full eleven-round local run recorded gains in 706 of 710 Routing cases including all 32 new cases. The slower cases were `schemes bytes 257`, `prefix trace 256`, `prefix trace 1024`, `host match host static 0`. A separate 19-round comparison of the affected groups recorded gains in 90 of 90 without preload and 90 with preload.

In the 15-round comparison, all 32 new cases improved over PHP without preload and 31 with preload. The preloaded regular generator was slower with a partial parameter map. In a 21-round comparison of 92 cases, 92 improved without preload and 91 with preload. The slower case was the compiled generator reading a context value. A 31-round run of the 32 parameter cases recorded gains in 32 without preload and 32 with preload. The preloaded regular partial map took 1,186.1 ns in PHP and 1,119.8 ns with Rust and the compiled context read took 924.1 ns in PHP and 821.2 ns with Rust. Extra query keys still cost more than in the previous extension.

The [previous Linux run](https://github.com/taciclei/symfony/actions/runs/50613434978/job/156175063347) recorded gains on 675 of 678 Routing, all 23 dispatch and 728 of 731 HTTP cases. Locally, all 23 dispatch, all four controller and all 731 HTTP medians improved. The three slower Linux HTTP cases improved in a 17-round local comparison, where `bodyNoArray` took 489.9 ns in PHP and 526.4 ns with Rust. A 25-round repeat of the body checks measured 496.3 ns in PHP and 473.1 ns with Rust. The component performance gate remains open.

## Query defaults

The [regular and compiled generators](../src/Symfony/Component/Routing/Generator/UrlGenerator.php) remove extra query values that compare equal to route defaults. [Rust](src/routing/generation.rs) checks the original integer and binary string keys. Zend compares scalar values and null using PHP equality, so a default of `10` also removes `'010'`. Values under other keys remain in their original order. A scalar list under a disjoint key can also skip recursive object conversion.

The first associative difference still binds the PHP function in its namespace. Objects, references, arrays requiring comparison and deeper nesting keep the original PHP callback. Merging explicit or default `_query` values invalidates the earlier check for plain values. PHP still converts objects, extracts the fragment and calls `http_build_query`. The [integration check](integration/route-query.php) compares six binding sequences with OPcache disabled, enabled and preloaded.

The first prototype skipped comparisons only for disjoint keys. A second version left mixed results on the PHP path, where it repeated the earlier lookups. The final implementation copies the table only on the first removal. It returns a shared empty array when removing a single value. A stress check caught a leak with immutable OPcache literals. The first copy retained the original flags and leaked 376 bytes per associative array or 216 per packed array. Initializing a fresh PHP value with the copied table restored refcounting. The new check failed on the leaking implementation. Release and debug PHP now show zero growth over 131,072 calls after 1,024 warmups, with and without preload.

All 1,709 original Routing cases and [22 additional cases](tests/RouteQueryDefaultsTest.php) passed in both backends. The additional cases make 386 assertions. An isolated strict comparison caused one original failure and seven new failures. Two simultaneous runs of the dumper tests shared a temporary filename. The full debug suite passed again with its own temporary directory. CLI and FPM agreed on 23,104 query sequences across the upstream, local PHP and native backends. The runs include invalid UTF-8, numeric keys, references, default collisions, explicit overrides and fragments.

The table shows selected results for the [24 new cases](benchmarks/route-query-defaults.php) from a 112-case comparison on macOS arm64 with PHP 8.5.6. Each median is in nanoseconds over 15 rounds of 5,700 calls. The previous extension is `79927962c0`. All 112 cases improved over upstream PHP in both modes. All 24 query cases also improved over the previous extension.

| Case | PHP | Previous | Rust | PHP preloaded | Previous preloaded | Rust preloaded |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `query defaults regular one` | 1,207.7 | 1,031.0 | 967.0 | 1,183.8 | 1,009.3 | 941.5 |
| `query defaults regular same` | 1,219.8 | 1,261.6 | 1,177.5 | 1,202.9 | 1,235.4 | 1,161.7 |
| `query defaults regular loose` | 1,225.9 | 1,279.9 | 1,188.3 | 1,215.8 | 1,263.2 | 1,165.9 |
| `query defaults regular mixed` | 1,563.0 | 1,442.9 | 1,401.5 | 1,532.3 | 1,435.2 | 1,380.3 |
| `query defaults regular explicit` | 1,795.1 | 1,482.0 | 1,440.8 | 1,789.6 | 1,456.7 | 1,430.9 |
| `query defaults regular fragment` | 1,692.3 | 1,498.8 | 1,441.8 | 1,670.3 | 1,484.6 | 1,443.1 |
| `query defaults regular nested` | 1,809.3 | 1,748.3 | 1,369.9 | 1,789.9 | 1,725.1 | 1,363.6 |
| `query defaults compiled one` | 1,039.4 | 885.3 | 817.8 | 1,038.4 | 892.9 | 827.7 |
| `query defaults compiled same` | 1,114.5 | 1,104.5 | 1,018.9 | 1,112.7 | 1,116.2 | 1,039.2 |
| `query defaults compiled loose` | 1,125.1 | 1,129.2 | 1,032.1 | 1,123.4 | 1,140.7 | 1,043.7 |
| `query defaults compiled mixed` | 1,435.5 | 1,292.9 | 1,244.1 | 1,448.7 | 1,309.4 | 1,255.3 |
| `query defaults compiled explicit` | 1,680.0 | 1,321.6 | 1,287.2 | 1,691.3 | 1,336.3 | 1,306.6 |
| `query defaults compiled fragment` | 1,787.6 | 1,349.5 | 1,291.5 | 1,765.1 | 1,361.8 | 1,312.4 |
| `query defaults compiled nested` | 1,685.3 | 1,770.6 | 1,219.6 | 1,705.7 | 1,808.5 | 1,230.6 |

The full local comparison recorded gains on 734 of 734 Routing cases including 24 of 24 new cases over eleven rounds. All 23 dispatch and four controller medians improved. The seven-round HTTP comparison recorded gains on 731 of 731 cases.

The [preceding Linux comparison](https://github.com/taciclei/symfony/actions/runs/50615063857/job/156180211115) recorded gains on 708 of 710 Routing, 23 of 23 dispatch and 730 of 731 HTTP cases. In a separate local check of the slower cases, `absent chain 0` took 42.4 ns in PHP and 41.6 ns with Rust and `capture replace` took 84.7 ns in PHP and 79.6 ns with Rust over 19 rounds. The preloaded repeat of 64 cases had one slower median for `route chain 0` at 51.5 ns in PHP and 52.1 ns with Rust. Over 31 rounds, the preloaded case took 51.6 ns in PHP and 50.9 ns with Rust. Without preload it took 52.0 ns in PHP and 51.7 ns with Rust. The 25-round network comparison measured `networkTrusted` at 106.9 ns in PHP and 76.6 ns with Rust. These are local results. The component performance gate remains open.

## Optional path segments

Both [generators](../src/Symfony/Component/Routing/Generator/UrlGenerator.php) can omit trailing variables that retain their defaults. For example, `/archive/{year}/{month}` produces `/archive` when both values are unchanged. Changing only the month also brings back the year. An important variable such as `{!page}` remains in the path.

[Rust](src/routing/generation.rs) checks up to sixteen variable names. Each supplied key must fill a distinct slot so extra query keys remain visible. For multiple missing names it also verifies that each has a default. In that case PHP can skip flipping the variable list and comparing the keys twice. The generator still reads the context and gives explicit parameters priority over context values and defaults.

Calling a second helper for single variables slowed important and context cases in the prototype. The generator now calls it only after confirming several defaulted names. Symfony stores tokens in reverse order. Rust can skip two or more consecutive optional variables when the merged value is null or is a string, integer or boolean identical to its default. It returns an empty path, a literal or a short list of remaining tokens. Long prefixes stay in PHP when copying would cost more than the skipped work. PHP checks emitted segments in order and handles conversions, requirement errors and logging.

All 1,709 original Routing cases and [23 additional cases](tests/RouteOptionalPathTest.php) passed in both backends. The new cases make 370 assertions. Disabling the important flag in an isolated build left the original suite green and failed two additional cases. A second check caught premature destruction of custom token metadata in an early build, with and without preload. The final implementation leaves those tokens in PHP. An [integration check](integration/route-optional.php) exercises six namespace binding sequences with OPcache disabled, enabled and preloaded.

Upstream PHP, local PHP and the extension agreed on 23,104 input sequences under CLI and FPM. These cover references, context overrides, missing variables, invalid UTF-8, requirements, query keys and fragments. Release and debug PHP showed zero retained bytes over 131,072 calls after 1,024 warmups in both preload modes. Forced tracing JIT passed all 1,702 supplemental HTTP checks with Rust. Both PHP builds still reproduced the property hook read count differences.

The full local comparison on macOS arm64 with PHP 8.5.6 recorded lower medians in 782 of 782 Routing cases, all 23 dispatch cases and all four controller cases over eleven rounds. The seven-round HTTP comparison recorded gains in 729 of 731 cases. The slower cases were `virtual attribute`, `matchOverrideMiss`. Over 31 additional rounds of 30,000 calls, `virtual attribute` took 129.3 ns in PHP and 128.7 ns with Rust and `matchOverrideMiss` took 139.1 ns in PHP and 136.3 ns with Rust. This repeat recorded gains in 54 of 54 cases.

In a three-way comparison with PHP and the preceding extension `b6cabfaed1`, 159 of 160 cases improved over PHP without preload and 139 with preload. Among the 48 new cases, 48 and 31 improved over PHP, and 36 and 23 improved over the previous extension. The machine experienced heavy load and clock jumps during these runs. A 19-round repeat covering all slower cases recorded gains in 117 of 118 cases without preload and 118 with preload. The slower case was `optional path regular important`. The table shows a separate run of the [48 optional path cases](benchmarks/route-optional-path.php) over 31 rounds of 11,500 calls per backend. All 48 medians improved over PHP in both modes. Times are in nanoseconds per call.

| Case | PHP | Rust | PHP preloaded | Rust preloaded |
| --- | ---: | ---: | ---: | ---: |
| `optional path regular two` | 910.0 | 782.2 | 896.6 | 760.9 |
| `optional path regular six` | 1,135.1 | 835.8 | 1,114.9 | 823.5 |
| `optional path regular prefix` | 1,269.4 | 1,132.8 | 1,240.3 | 1,121.4 |
| `optional path regular required` | 1,220.5 | 1,128.0 | 1,191.4 | 1,105.8 |
| `optional path regular mixed` | 1,456.3 | 1,395.0 | 1,433.5 | 1,377.1 |
| `optional path regular changed` | 1,796.3 | 1,755.8 | 1,765.5 | 1,731.0 |
| `optional path regular important` | 1,031.4 | 993.5 | 995.7 | 978.9 |
| `optional path compiled two` | 820.3 | 646.9 | 813.7 | 657.9 |
| `optional path compiled six` | 1,042.7 | 701.3 | 1,035.1 | 715.0 |
| `optional path compiled prefix` | 1,164.0 | 986.7 | 1,163.3 | 997.0 |
| `optional path compiled required` | 1,105.6 | 977.2 | 1,099.5 | 982.1 |
| `optional path compiled mixed` | 1,350.5 | 1,249.8 | 1,347.2 | 1,253.8 |
| `optional path compiled changed` | 1,685.3 | 1,608.9 | 1,674.3 | 1,614.6 |
| `optional path compiled important` | 919.1 | 849.3 | 913.1 | 852.8 |

The [previous Linux comparison](https://github.com/taciclei/symfony/actions/runs/50618360504/job/156190415920) recorded gains on 733 of 734 Routing, 23 of 23 dispatch and 728 of 731 HTTP cases. In the 19-round local repeat, `match page` took 1,049.9 ns in PHP and 1,014.5 ns with Rust. In 21 local rounds, `inheritedDirectiveHas` took 52.9 ns in PHP and 45.8 ns with Rust, `bodyForm` took 119.1 ns in PHP and 99.6 ns with Rust and `bodyNoArray` took 475.0 ns in PHP and 459.6 ns with Rust. Component performance remains under review.

## Path and host validation patterns

For a path like `/news/{slug}`, [Symfony](../src/Symfony/Component/Routing/Generator/UrlGenerator.php) validates the value of `slug` independently of the adjacent parts of the URL. The requirement `(?<=/news/)[a-z]+(?=/)` becomes `#^(?:[a-z]+)$#i`. Both URL generators now use [a standalone Rust module](src/routing/validation.rs) for this step. It removes positive and negative lookaheads and lookbehinds, skips escaped bytes, balances parentheses within assertions and adds the UTF-8 modifier when required. PHP runs the resulting pattern with PCRE. It still converts parameters, visits the last variable first and reports the original requirement in exceptions and log messages.

The [adapter](src/routing.rs) uses a 256-byte stack buffer. A requirement longer than the available space, nesting beyond eight levels in an assertion, an incomplete assertion or an unsupported token returns control to PHP. The [Zend bridge](src/zend_bridge.c) also preserves custom PCRE limits, prior errors and execution observers. Path and host checks separately bind the PHP function in their namespace before using the native helper. The [integration check](integration/route-emitted.php) covers six binding sequences including disabled validation and late overrides, with OPcache off, enabled and preloaded.

All 1,709 original Routing cases and [19 new cases](tests/RouteEmittedPathTest.php) passed with both backends. The new cases make 230 assertions. Deliberately retaining lookarounds in a separate build broke four original cases and fifteen additional ones with and without preload. The PHP reference, local PHP and the extension agreed on 23,104 input sequences in CLI and PHP-FPM. These cover both generators, all three validation modes, UTF-8 errors, repeated references and values from the host and path. In the first local run a concurrent Composer class map rebuild prevented sixteen HTTP tests from loading `BareSessionHandler`. Running the full suite after restoring normal autoloading resolved the conflict. The authoritative autoload check runs separately.

Of 250,000 generated byte strings, 105,552 returned native patterns. All matched the PHP transformation, including 61,712 changed by assertion removal. The remaining 144,448 went to PHP. The comparison used release and debug PHP with PCRE JIT enabled and disabled. A memory check retained zero additional bytes over 131,072 iterations after 1,024 warmups in both builds, with and without preload. Forced tracing JIT passed all 1,702 supplemental HTTP checks with Rust. Both PHP builds still reproduced the existing property hook count differences.

A prototype that only checked for `(?` in PHP improved 26 of 28 cases over the previous extension. It slowed the two lookaround cases. The first Rust implementation improved all 28 cases over both PHP and `2d7e6a2eb1` in 15 rounds with and without preload. A wider comparison measured gains over PHP on 187 of 188 cases without preload and 184 with preload. The final implementation separates the byte transformation from the Zend adapter. In the first full local comparison before separation, 805 of 810 Routing cases improved. The slower cases were `expression trace wide`, `host match host static 0`, `host match vars static 0`, `localized regular regional 512`, `optional path regular root`. After separation, 806 of 810 improved over eleven rounds, including all 28 new cases. The slower cases were `route chain 0`, `match page`, `trace many`, `optional path regular one`. A repeat of the seven affected groups with 19 rounds recorded gains in 236 of 236 cases.

The table shows medians in nanoseconds per call on macOS arm64 with PHP 8.5.6. A 25-round run under load recorded gains over PHP in 25 of 28 cases without preload and 28 with preload. The slower cases were `emitted path regular string`, `emitted path compiled number`, `emitted path compiled string`. A separate run over 31 rounds of 13,000 calls recorded gains in 28 of 28 cases without preload and 28 with preload. Against the previous extension the counts were 26 and 27. The exceptions were `emitted path regular letters` (16/31 faster), `emitted path compiled number` (15/31 faster) without preload and `emitted path regular spaces` (15/31 faster) with preload. The [benchmark](benchmarks/route-emitted-path.php) checks each generated URL before and after timing.

| Case | PHP | Previous | Rust | PHP preloaded | Previous preloaded | Rust preloaded |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `emitted path regular number` | 1,082.6 | 1,016.3 | 1,007.6 | 1,049.6 | 975.3 | 968.6 |
| `emitted path regular letters` | 1,066.2 | 992.9 | 993.6 | 1,040.6 | 958.3 | 956.3 |
| `emitted path regular lookaround` | 1,141.4 | 1,047.8 | 1,004.8 | 1,071.3 | 997.2 | 958.5 |
| `emitted path regular utf8` | 1,264.0 | 1,062.5 | 1,036.7 | 1,212.7 | 1,034.7 | 1,014.1 |
| `emitted path regular spaces` | 1,271.1 | 1,080.7 | 1,034.1 | 1,208.9 | 1,018.5 | 1,019.0 |
| `emitted path regular several` | 1,994.4 | 1,860.1 | 1,714.5 | 1,930.8 | 1,772.7 | 1,692.8 |
| `emitted path regular host` | 1,459.4 | 1,325.1 | 1,321.4 | 1,376.2 | 1,268.1 | 1,254.5 |
| `emitted path compiled number` | 977.0 | 845.9 | 855.5 | 959.3 | 858.0 | 849.8 |
| `emitted path compiled letters` | 972.1 | 834.0 | 827.6 | 954.2 | 847.6 | 837.5 |
| `emitted path compiled lookaround` | 1,021.6 | 866.2 | 838.5 | 995.6 | 879.7 | 842.9 |
| `emitted path compiled utf8` | 1,147.9 | 909.2 | 898.1 | 1,140.0 | 918.6 | 897.9 |
| `emitted path compiled spaces` | 1,156.8 | 904.6 | 890.8 | 1,124.1 | 908.0 | 890.3 |
| `emitted path compiled several` | 1,883.6 | 1,665.0 | 1,576.3 | 1,842.1 | 1,655.0 | 1,571.8 |
| `emitted path compiled host` | 1,376.5 | 1,170.3 | 1,143.9 | 1,308.8 | 1,149.4 | 1,129.3 |

All 23 dispatch and four controller medians improved. The seven-round HTTP comparison recorded gains in 730 of 731 cases before separation and 730 afterward. The slower case was `limit override 16` in the first run and `limit override 64` in the second. The 19-round repeat recorded gains in 76 of 76 cases.

The [preceding Linux run](https://github.com/taciclei/symfony/actions/runs/50628267144/job/156221312276) recorded gains on 781 of 782 Routing, 23 of 23 dispatch and 730 of 731 HTTP cases. A separate local repeat covered 94 Routing cases. Without preload, `match page` took 1,045.5 ns in PHP and 1,016.8 ns with Rust. Preloading reduced those times to 1,022.7 ns and 1,011.2 ns respectively. The HTTP repeat measured `missingRequestSession` at 311.4 ns in PHP and 295.0 ns with Rust. The component performance gate remains open.

## Capture groups

[RouteCompiler](../src/Symfony/Component/Routing/RouteCompiler.php) wraps each route variable in a named group. A requirement such as `(?<lang>fr|en)-(\d+)` must first become `(?:fr|en)-(?:\d+)` so that matching only exposes the route variable. This applies to paths and hosts.

The [Rust scanner](src/routing/groups.rs) walks bytes, including escaped characters, lookarounds and the three named group syntaxes. It follows Symfony's traversal even for a terminal `()`, parentheses inside a character class and incomplete names. A failed search for a closing angle bracket or quote rules out that delimiter for the rest of the scan. This keeps runs of incomplete names linear. Unchanged bytes stay borrowed. A single output buffer holds any edits. This module has no Zend dependency.

PHP skips conversion if there is no opening parenthesis. Otherwise [the adapter](src/routing.rs) lets the original code bind each of the three conditional calls independently. An integer result tells PHP to use that code and only record the binding after a successful return. A string is ready for the token. Custom functions, execution observers, prior PCRE errors and nonstandard PCRE limits retain PHP execution. The original requirement in the route stays intact.

### Compiler checks

- All 1,709 upstream cases and [20 additional cases](tests/RouteCaptureGroupsTest.php) passed in both modes with and without preload. The [namespace checks](integration/route-groups.php) compared six binding orders. An isolated build omitting `?:` broke 15 upstream and 18 additional cases in both configurations.
- The standalone scanner, direct extension call and route compiler agreed with the pinned PHP compiler on 50,000 generated byte strings. CLI and reused PHP-FPM workers agreed across 23,104 path and host combinations. Release and debug builds retained zero extra PHP heap bytes over 131,072 iterations after warmup.
- Composer's ordinary and authoritative class maps passed the lifecycle checks. All 1,702 HTTP checks passed with the extension under forced tracing JIT. The pinned and local PHP implementations reproduced the two property read count differences in `ServerBagBoundaryTest` and `HeaderBagBoundaryTest` under that setting.

### Compiler timings

The [benchmark](benchmarks/route-capture-groups.php) calls `RouteCompiler::compile()` on each iteration to avoid the cached result in `Route::compile()`. It checks the tokens and the compiled result outside the timed loop. The initial prototype lost a small amount on an escaped path and a short numeric rule across two runs. Moving the dispatch into the compiler and skipping the helper for rules without parentheses removed a PHP method call.

The table reports median nanoseconds per compilation over 31 rounds of 6,100 operations on macOS arm64 with PHP 8.5.6. Previous refers to `59728cd6c9`. All 24 medians improved over that build in both configurations. Against the pinned PHP implementation, 24 of 24 improved without preload and 23 of 24 with preload. The slower case was `capture groups host escaped`.

| Case | PHP | Previous | Rust | PHP preloaded | Previous preloaded | Rust preloaded |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `capture groups path number` | 1,929.1 | 1,935.1 | 1,875.5 | 2,025.4 | 1,953.5 | 1,889.2 |
| `capture groups path escaped` | 1,973.0 | 1,992.2 | 1,936.7 | 2,093.0 | 2,015.2 | 1,946.0 |
| `capture groups path plain` | 2,143.7 | 2,136.3 | 1,970.7 | 2,229.1 | 2,158.0 | 2,053.6 |
| `capture groups path named` | 2,197.3 | 2,208.3 | 2,003.1 | 2,247.2 | 2,232.5 | 2,095.2 |
| `capture groups path nested` | 2,598.0 | 2,597.3 | 2,006.8 | 2,646.5 | 2,604.2 | 2,034.0 |
| `capture groups path utf8` | 2,508.8 | 2,546.1 | 2,025.7 | 2,735.1 | 2,574.4 | 2,055.8 |
| `capture groups path many` | 7,089.0 | 7,088.4 | 2,222.5 | 7,804.0 | 7,295.7 | 2,270.3 |
| `capture groups host number` | 2,450.1 | 2,494.5 | 2,394.9 | 2,522.1 | 2,514.2 | 2,497.7 |
| `capture groups host escaped` | 2,487.5 | 2,509.2 | 2,460.2 | 2,500.1 | 2,590.3 | 2,513.0 |
| `capture groups host plain` | 2,666.2 | 2,652.6 | 2,489.3 | 2,704.9 | 2,670.9 | 2,656.5 |
| `capture groups host named` | 2,706.1 | 2,707.0 | 2,506.2 | 2,835.9 | 2,839.1 | 2,563.3 |
| `capture groups host nested` | 3,130.9 | 3,143.0 | 2,550.2 | 3,163.8 | 3,274.6 | 2,773.6 |
| `capture groups host utf8` | 3,023.6 | 3,026.8 | 2,542.7 | 3,056.9 | 3,341.2 | 2,661.1 |
| `capture groups host many` | 7,570.3 | 7,627.1 | 2,711.9 | 7,834.1 | 7,918.5 | 2,827.9 |

In the full 11-round comparison, 833 of 834 Routing medians improved. The slower case was `capture groups host escaped`. For the escaped host the medians were 2,441.4 ns in PHP and 2,491.5 ns with Rust. Repeating all 24 cases over 19 rounds gave 2,481.9 ns in PHP and 2,421.9 ns with Rust, with Rust faster in 19 rounds. A further 21 rounds of 9,800 operations showed gains in 23 of 24 without preload and 24 of 24 with preload. The slower case was `capture groups host number`. Without preload, the numeric host measured 2,462.3 ns in PHP and 2,465.4 ns with Rust. The preloaded escaped host measured 2,471.9 ns in PHP and 2,435.3 ns with Rust. Small differences on short rules vary across runs.

All 23 dispatch and four controller medians improved. The seven-round HTTP run recorded gains in 730 of 731 cases. The slower case was `virtual expression`. It took 258.0 ns in PHP and 260.7 ns with Rust. All 30 cases improved in the 19-round follow-up, including the same expression at 256.6 ns in PHP and 251.1 ns with Rust. The component performance gate remains open.

The [previous Linux run](https://github.com/taciclei/symfony/actions/runs/50630075161/job/156226923794) at `59728cd6c9` recorded gains on all 810 Routing cases, all 23 dispatch cases and 730 of 731 HTTP cases. The new compiler measurements are local.

## Default requirements

For `/{page}.{format}`, the dot separates the page from the optional format. Symfony compiles `page` to `[^/\.]++`, which stops at either a slash or a dot. In `/{id}{page}.{format}`, the rule for `id` becomes `[^/\.]+` so that matching can give characters back to `page`. In host names the default separator is a dot.

The [Rust renderer](src/routing/separator.rs) skips consecutive placeholders until it reaches the first static character. It quotes the separator and selects the quantifier in a nine-byte buffer. The separator search treats `{!page}` as literal text, just as the original compiler does at this stage. The two rules for an empty suffix are rendered once and interned by Zend at module startup. Neither rule refers to a request or a route.

[RouteCompiler](../src/Symfony/Component/Routing/RouteCompiler.php) still reads the requirement through the route and obtains the suffix with PHP's original `substr` call. PHP binds each of the six conditional calls separately, including both uses of `preg_quote` and both uses of `preg_match`. Subclasses, namespace overrides, observed execution, prior PCRE errors, custom PCRE limits and failed character reads keep the original PHP branch.

### Default requirement checks

- The unchanged 1,709 Routing tests and [27 additional cases](tests/RouteDefaultPatternTest.php) passed in both modes with and without preload. They cover all separator characters, adjacent variables, binary data, a compiler with a custom separator set and optional formats through both matchers and URL generation. [Eight binding sequences](integration/route-separators.php) compared the calls seen by PHP before and after late function declarations.
- An isolated build forcing the possessive quantifier broke 12 upstream and 12 new cases. All existing tests stayed unchanged.
- The standalone Rust function and extension agreed on 75,000 generated suffixes. All 57,970 native patterns matched the pinned compiler. The remaining 17,030 cases requested PHP handling, including 12,412 that produced a PHP diagnostic in the reference run.
- CLI and reused PHP-FPM workers agreed across 23,104 path and host combinations. Release and debug builds retained zero extra PHP heap bytes over 131,072 iterations after warmup. Normal and authoritative Composer autoloading passed. Under forced tracing JIT, all 1,702 HTTP checks passed with the extension. Both PHP builds reproduced the two property read count differences in `ServerBagBoundaryTest` and `HeaderBagBoundaryTest`.

### Default requirement timings

The [benchmark](benchmarks/route-default-pattern.php) measures `RouteCompiler::compile()`, checks the variable's rule and compares the entire compiled route before and after timing. The first prototype allocated a fresh string for every terminal variable. It lost a small amount on the last host variable without preload and the last path variable with preload. Reusing the two interned rules and assigning the result directly to the token variable improved all 28 cases in both 13-round trials.

The table reports median nanoseconds per compilation over 31 rounds of 4,600 operations on macOS arm64 with PHP 8.5.6. Previous refers to `2379e573ab`. All 28 medians improved over both PHP and the previous extension, with and without preload. The time saved over PHP ranged from 0.8% to 19.8% without preload and 2.4% to 19.0% with preload.

| Case | PHP | Previous | Rust | PHP preloaded | Previous preloaded | Rust preloaded |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `default pattern path last` | 1,897.4 | 1,894.5 | 1,830.4 | 1,936.3 | 1,939.0 | 1,868.7 |
| `default pattern path literal` | 2,106.3 | 2,089.8 | 1,920.8 | 2,133.4 | 2,101.0 | 1,968.8 |
| `default pattern path optional` | 3,241.0 | 3,250.3 | 2,891.2 | 3,305.0 | 3,342.7 | 2,973.7 |
| `default pattern path adjacent` | 2,800.3 | 2,794.9 | 2,617.5 | 2,840.7 | 2,822.4 | 2,771.6 |
| `default pattern path following` | 4,127.3 | 4,123.8 | 3,478.2 | 4,322.9 | 4,226.1 | 3,628.1 |
| `default pattern path several` | 5,300.0 | 5,333.1 | 4,321.5 | 5,421.0 | 5,388.5 | 4,388.6 |
| `default pattern path multiple` | 5,450.9 | 5,524.0 | 4,468.3 | 5,528.6 | 5,515.1 | 4,612.2 |
| `default pattern host last` | 2,206.4 | 2,252.5 | 2,187.7 | 2,279.1 | 2,271.3 | 2,213.0 |
| `default pattern host literal` | 2,519.0 | 2,520.1 | 2,386.5 | 2,515.9 | 2,537.7 | 2,453.0 |
| `default pattern host optional` | 3,439.6 | 3,446.6 | 3,078.1 | 3,435.9 | 3,518.2 | 3,178.9 |
| `default pattern host adjacent` | 3,157.5 | 3,141.8 | 2,913.5 | 3,155.1 | 3,214.3 | 3,005.0 |
| `default pattern host following` | 4,485.7 | 4,470.0 | 3,859.0 | 4,580.5 | 4,678.8 | 3,902.8 |
| `default pattern host several` | 5,820.0 | 5,679.4 | 4,666.7 | 5,733.6 | 5,845.1 | 4,824.1 |
| `default pattern host multiple` | 5,860.0 | 5,820.5 | 4,852.4 | 5,888.5 | 5,866.2 | 4,859.2 |

In a further 21 rounds of 7,000 operations, 28 of 28 cases improved without preload and 27 of 28 with preload. The slower case was `default pattern host last`.

The full 11-round comparison recorded gains in 860 of 862 Routing cases including 27 of the 28 new cases. The slower cases were `capture groups path escaped`, `default pattern host adjacent`. The 19-round follow-up showed gains in 125 of 127. The slower cases were `capture groups host escaped`, `default pattern path last`.

On the adjacent host, the full run measured 3,176.8 ns in PHP and 3,221.7 ns with Rust. The repeat measured 3,245.2 ns in PHP and 3,059.1 ns with Rust. Small differences in terminal cases vary between runs.

All 23 dispatch and 4 controller medians improved. The seven-round HTTP run recorded gains in 730 of 731 cases. The slower case was `virtual expression`. The 19-round follow-up showed gains in 135 of 135.

The `virtual expression` case measured 260.3 ns in PHP and 269.8 ns with Rust in the full run and 257.9 ns in PHP and 252.9 ns with Rust in the follow-up. A separate 25-round run of 21,500 operations recorded 256.8 ns in PHP and 254.2 ns with Rust, with lower extension times in 17 rounds.

The [previous Linux run](https://github.com/taciclei/symfony/actions/runs/50631615839/job/156231725903) at `2379e573ab` recorded gains on 828 of 834 Routing cases, all 23 dispatch cases and 726 of 731 HTTP cases. Both local follow-ups include all cases without a gain in that Linux run. The performance gate remains open.

## Compiled expressions

The slash in `/{id}` stays mandatory when `id` has a default. In `/news/{id}`, the slash before the identifier belongs to the optional group. For `/news/{year}/{month}` with defaults for both variables, closing both groups at the last variable lets the month disappear on its own or together with the year.

The [Rust renderer](src/routing/expression.rs) borrows the text, separator, constraint and name from each token in route order. It quotes literal bytes, including NUL, copies constraints verbatim and writes named captures into one output buffer. Host expressions carry the case-insensitive modifier. The [PHP compiler](../src/Symfony/Component/Routing/RouteCompiler.php) still handles UTF-8 flags on the expression and its variable tokens. For a literal route it can use the text as the static prefix and skip the optional variable scan.

PHP first executes each of the three calls to `preg_quote` and the call to `str_repeat` as it encounters them. The extension records which of these sites have bound the built-in function. This keeps later declarations of functions in the Routing namespace observable at the remaining sites. A custom function, an unexpected token layout, an execution hook or a nonstandard PCRE state leaves rendering to PHP. The native code keeps no token references across calls.

### Expression checks

- The unchanged 1,709 Routing tests and [12 additional cases](tests/RouteCompiledPatternTest.php) passed with both backends, with and without preload. The additional tests cover raw bytes, important variables, optional groups, host and path modifiers, URL generation and both matchers. [Seven scenarios](integration/route-expression-parts.php) compared PHP function bindings, call order and output.
- An isolated build using `(?<` in place of `(?P<` broke 23 of the 53 original RouteCompiler cases and nine new cases. Only the implementation changed for this check.
- The [standalone Rust function](src/routing/expression.rs) and both release and debug builds of the extension agreed with the pinned PHP compiler on 25,000 generated token sequences. All 23,104 path and host combinations agreed in CLI and reused PHP-FPM workers. PHP heap usage after warmup stayed constant over 131,072 iterations in each build, with and without preload.
- Regular and authoritative Composer autoloading passed. Under forced tracing JIT the extension passed 1,702 HTTP checks. Both PHP builds reproduced the two property read count differences in `ServerBagBoundaryTest` and `HeaderBagBoundaryTest`.

### Expression timings

The [benchmark](benchmarks/route-compiled-pattern.php) measures full `RouteCompiler::compile()` calls. It checks the expressions before timing and compares the entire compiled route afterwards. Reserving room for the variable name, constraint and trailing modifiers reduced reallocations on long rules. Skipping two scans on literal paths reduced the `literal` median from 868.3 to 808.0 ns in the preliminary runs.

The table reports median nanoseconds per compilation over 31 rounds of 6,100 operations on macOS arm64 with PHP 8.5.6. Previous refers to `feafae9f7e`. All 16 cases improved over PHP in both modes. The time saved ranged from 5.3% to 20.7% without preload and 5.4% to 23.7% with preload. Against the previous extension the counts were 16 and 15. The preloaded `leading` case took 2,753.3 ns previously and 2,754.3 ns here.

| Case | PHP | Previous | Rust | PHP preloaded | Previous preloaded | Rust preloaded |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `compiled pattern literal` | 922.8 | 931.9 | 843.4 | 948.4 | 941.5 | 883.7 |
| `compiled pattern symbols` | 904.1 | 928.8 | 835.2 | 928.6 | 982.0 | 860.4 |
| `compiled pattern long` | 3,103.6 | 3,129.0 | 2,713.1 | 3,269.2 | 3,267.3 | 2,863.3 |
| `compiled pattern bytes` | 820.2 | 806.4 | 731.6 | 823.9 | 825.2 | 753.9 |
| `compiled pattern required` | 1,779.5 | 1,715.4 | 1,655.6 | 1,846.6 | 1,767.1 | 1,744.3 |
| `compiled pattern optional` | 1,684.5 | 1,637.6 | 1,581.3 | 1,775.7 | 1,702.9 | 1,610.3 |
| `compiled pattern important` | 1,667.3 | 1,613.1 | 1,579.2 | 1,714.3 | 1,709.1 | 1,622.5 |
| `compiled pattern trailing` | 1,913.5 | 1,921.2 | 1,723.9 | 2,008.1 | 1,890.4 | 1,865.3 |
| `compiled pattern nested` | 3,294.5 | 2,945.5 | 2,611.0 | 3,603.7 | 2,923.9 | 2,750.6 |
| `compiled pattern leading` | 2,962.0 | 2,736.3 | 2,568.4 | 3,126.4 | 2,753.3 | 2,754.3 |
| `compiled pattern format` | 3,047.1 | 2,713.3 | 2,663.8 | 3,233.9 | 2,783.4 | 2,520.8 |
| `compiled pattern alternate` | 3,198.8 | 2,842.6 | 2,665.7 | 3,199.9 | 2,954.0 | 2,734.2 |
| `compiled pattern unicode` | 2,020.2 | 1,948.5 | 1,791.7 | 2,101.1 | 2,034.8 | 1,885.9 |
| `compiled pattern host` | 2,578.1 | 2,337.6 | 2,202.2 | 2,716.3 | 2,507.9 | 2,255.5 |
| `compiled pattern domain` | 1,543.1 | 1,557.8 | 1,408.5 | 1,566.2 | 1,656.4 | 1,463.7 |
| `compiled pattern both` | 3,933.3 | 3,603.8 | 3,457.3 | 4,146.9 | 3,801.3 | 3,375.4 |

An earlier 31-round trial during parallel validation recorded two preloaded medians just above PHP. The trailing variable measured 2,093.1 ns in PHP and 2,097.4 ns with Rust, and the literal domain measured 1,785.4 ns in PHP and 1,789.1 ns with Rust. A separate 21-round comparison of 7,000 operations improved on PHP in all 16 cases with and without preload. It beat the previous extension in 15 cases per mode, with `optional` behind without preload and `important` behind with preload.

The complete 11-round comparison recorded gains in 875 of 878 Routing cases, including all 16 new cases. The slower cases were `optional path regular root`, `optional path regular custom`, `default pattern host last`. A 19-round check covering the affected groups showed gains in 116 of 116.

All 23 dispatch and 4 controller medians improved. The seven-round HTTP run recorded gains in 731 of 731 cases. The 19-round follow-up showed gains in 30 of 30.

The [previous Linux run](https://github.com/taciclei/symfony/actions/runs/50633142454/job/156236597789) at `feafae9f7e` recorded gains on 861 of 862 Routing cases, all 23 dispatch cases and all 731 HTTP cases. The local follow-up included the one slower case, `capture groups path escaped`, which measured 1,975.5 ns in PHP and 1,842.9 ns with Rust. The performance gate remains open.

## Compiled static prefixes

The static prefix of `/news.{format}` is `/news.` for a required format. Setting a default, even `null`, shortens it to `/news`. In `/news/{id}` the prefix ends before the slash in either case. When the first token is a variable, Symfony checks the default even when the separator is a slash. A slash after literal text skips that check.

[RouteCompiler](../src/Symfony/Component/Routing/RouteCompiler.php) reuses the already extracted literal for paths and hosts without variables. With variables, the [Rust selector](src/routing/static_prefix.rs) reads at most two tokens in route order. The default lookup uses the current table on an initialized, concrete Route and tests key presence. It never converts the value. PHP handles virtual lookups on subclasses, lazy objects, unusual token layouts and observed execution. PHP also keeps the original logic when the extension is absent.

The adapter can reuse the literal or separator string. When it needs both pieces, Zend allocates the result directly. This removes a temporary Rust allocation and a second copy, which mattered on long prefixes. No route, token or default survives the native call through Rust ownership.

### Static prefix checks

- The unchanged 1,709 Routing tests and [19 additional cases](tests/RouteStaticPrefixTest.php) passed with both backends, with and without preload. They check default reads, important variables, non-ASCII separators, binary text, recompilation, and object defaults that throw on conversion. [Four callback scenarios](integration/route-prefix-callbacks.php) check thrown exceptions, mutation, recursive compilation and direct calls.
- A separate build dropping required separators failed one original RouteCompiler case and eight new cases. All test sources stayed intact.
- The release and debug builds agreed with PHP on 25,000 combinations of literal bytes, separators, numeric names and default values. CLI and reused PHP-FPM workers produced identical results on 23,104 path and host combinations, including subclasses and changes to defaults. Each build released every temporary object and retained zero additional PHP heap bytes over 131,072 iterations after warmup.
- Composer passed with both normal and authoritative autoloading. Under forced tracing JIT the extension passed 1,702 HTTP checks. Both PHP builds reproduced the two property read count differences in `ServerBagBoundaryTest` and `HeaderBagBoundaryTest`.

### Static prefix timings

The [benchmark](benchmarks/route-static-prefix.php) measures full `RouteCompiler::compile()` calls. It checks the prefix before timing and compares the entire compiled route afterwards. With preload, the initial long-prefix median was 3,718.8 ns. Writing the joined prefix into a single Zend string brought it to 3,638.1 ns. Reusing the extracted text on a literal path then brought that case from 833.0 to 802.8 ns.

The table reports median nanoseconds per compilation over 31 rounds of 6,100 operations on macOS arm64 with PHP 8.5.6. Previous refers to `0855e42006`. All 16 cases improved over PHP in both modes. The time saved ranged from 6.7% to 19.1% without preload and 6.5% to 17.6% with preload. Compared with the previous extension, 16 medians improved without preload and 14 with preload. The two exceptions were `followed` and `long`. In another 21 rounds of 7,000 operations, all 16 cases improved over both baselines in both modes.

| Case | PHP | Previous | Rust | PHP preloaded | Previous preloaded | Rust preloaded |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `static prefix literal` | 885.9 | 825.3 | 818.3 | 891.8 | 898.6 | 833.6 |
| `static prefix variable` | 1,714.6 | 1,629.5 | 1,588.1 | 1,774.9 | 1,809.3 | 1,617.3 |
| `static prefix optional` | 1,722.7 | 1,641.7 | 1,606.7 | 1,740.5 | 1,684.8 | 1,615.5 |
| `static prefix important` | 1,700.6 | 1,619.9 | 1,580.7 | 1,728.7 | 1,701.5 | 1,594.4 |
| `static prefix slash` | 1,898.1 | 1,733.4 | 1,697.1 | 1,909.7 | 1,745.2 | 1,725.3 |
| `static prefix dot` | 1,967.7 | 1,818.1 | 1,732.4 | 1,980.5 | 1,824.8 | 1,761.0 |
| `static prefix default` | 2,008.9 | 1,796.6 | 1,737.5 | 2,048.9 | 1,831.2 | 1,743.8 |
| `static prefix dash` | 1,947.8 | 1,811.7 | 1,722.5 | 1,992.9 | 1,885.2 | 1,757.0 |
| `static prefix space` | 1,904.2 | 1,765.7 | 1,693.8 | 1,914.4 | 1,786.8 | 1,754.4 |
| `static prefix adjacent` | 1,903.9 | 1,758.6 | 1,674.3 | 1,908.5 | 1,746.8 | 1,702.5 |
| `static prefix followed` | 3,232.4 | 2,698.3 | 2,615.4 | 3,288.6 | 2,749.0 | 2,854.0 |
| `static prefix lang` | 3,031.9 | 2,571.3 | 2,517.7 | 3,150.3 | 2,599.9 | 2,595.8 |
| `static prefix multi` | 3,158.4 | 2,611.7 | 2,553.6 | 3,163.7 | 2,661.0 | 2,626.2 |
| `static prefix unicode` | 1,940.9 | 1,819.5 | 1,746.9 | 1,971.5 | 1,819.8 | 1,771.9 |
| `static prefix binary` | 1,955.3 | 1,792.1 | 1,722.3 | 1,975.2 | 1,809.0 | 1,739.2 |
| `static prefix long` | 4,042.7 | 3,815.5 | 3,751.8 | 4,203.9 | 3,842.5 | 3,912.4 |

The full 11-round comparison recorded gains in all 894 Routing cases including the 16 new cases. A 19-round follow-up showed gains in all 102 cases from the selected groups.

All 23 dispatch and four controller medians improved. All 731 HTTP cases improved in the seven-round run. The 19-round follow-up confirmed the gains for the 30 cases it covered.

The [previous Linux run](https://github.com/taciclei/symfony/actions/runs/50634409158/job/156240603276) at `0855e42006` recorded gains on 875 of 878 Routing cases, all 23 dispatch cases and all 731 HTTP cases. The local follow-up included all three slower Linux cases, `absent chain 0`, `host trace host static 0`, `host trace mixed static 0`. The performance gate remains open.

## Common prefixes in the matcher

The matcher groups routes while building its cache. For `/articles/([^/]++)/edit` and `/articles/([^/]++)/export`, the shared pattern ends in `/e`. Its literal prefix stops at `/articles/`. The group can match many slugs, so using the whole pattern as literal text would lose matches.

[StaticPrefixCollection](../src/Symfony/Component/Routing/Matcher/Dumper/StaticPrefixCollection.php) asks [Rust](src/routing/common_prefix.rs) for both lengths. The scan starts after the current tree prefix. It keeps escaped bytes together, tracks nested parentheses and stops before an incomplete group or a disagreement about an optional group. On differing patterns, Rust accepts the same possessive character class that bypasses Symfony’s width probe. PHP still uses PCRE to decide whether other shared groups have fixed length.

Rust borrows both inputs for one call. Zend reuses complete strings and shares identical slices. The first call for each combination of PHP functions binds the original call sites. Namespaced overrides and observed execution retain the PHP path. A split inside UTF-8 backs up to the start of the character when both strings are valid. Invalid inputs that need a UTF-8 check go through PHP so that callers see the same PCRE error.

### Common prefix checks

- The original 1,709 Routing tests and [17 additional cases](tests/RouteCommonPrefixTest.php) passed in PHP and with Rust, with and without preload. They cover route order, cache output, host restrictions and the distinction between 404 and 405. [Eight callback scenarios](integration/route-common-callbacks.php) check function resolution, including late overrides.
- A separate build that truncated every match at the parent prefix failed 15 original cases and 14 new ones in both modes. All test sources stayed intact.
- In release and debug builds, 50,000 prefix pairs agreed with the pinned implementation on both byte strings and the final PCRE error. With the PCRE state reset, Rust handled 41,277 pairs directly and returned 8,723 to PHP.
- CLI and reused PHP-FPM workers agreed across 23,104 grouping inputs per pass, including 1,216 compiled cache dumps. Each build retained zero additional PHP heap bytes over 131,072 iterations after warmup. Both Composer autoload modes passed.
- Forced tracing JIT passed 1,702 HTTP checks with Rust. Both PHP builds reproduced two property read count differences in `ServerBagBoundaryTest` and `HeaderBagBoundaryTest`. A scoped PHPStan comparison found the same diagnostic in both sources for the deliberately failing PCRE width probe.

### Common prefix timings

The [benchmark](benchmarks/route-common-prefix.php) measures construction of a complete prefix tree with one to sixteen calls to `addRoute()`. It checks the resulting tree outside the timed loop. These figures describe cache construction, without any estimate of request throughput.

The first version lost to PHP on `variable`, `order`, `wide` and `deep` in both modes. A failed PCRE width probe left an error that disabled subsequent literal comparisons. The adapter now checks the PCRE state only when the scan replaces an actual match. The error remains visible after a literal comparison. All 16 cases improved in both modes over 13 rounds after this change.

Each cell reports median nanoseconds per tree over 31 rounds on macOS arm64 with PHP 8.5.6. Each round builds as many whole trees as fit in 6,100 route insertions. Previous refers to `100ca8b630`. Compared with PHP, time fell by 33.5% to 95.3% without preload and 34.3% to 95.4% with preload. All 16 medians also improved over the previous extension. A second comparison across 21 rounds with 7,000 insertions per round confirmed all 16 gains against both baselines in both modes.

| Case | PHP | Previous | Rust | PHP preloaded | Previous preloaded | Rust preloaded |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `common prefix one` | 491.9 | 492.1 | 295.9 | 491.7 | 494.8 | 294.5 |
| `common prefix siblings` | 2,353.8 | 2,351.7 | 1,100.7 | 2,399.0 | 2,396.0 | 1,106.0 |
| `common prefix unrelated` | 2,169.5 | 2,166.2 | 1,284.5 | 2,197.9 | 2,189.9 | 1,298.3 |
| `common prefix long` | 48,780.5 | 48,817.7 | 2,271.4 | 49,769.6 | 50,832.0 | 2,274.8 |
| `common prefix nested` | 4,481.7 | 4,478.4 | 2,266.4 | 4,485.8 | 4,584.9 | 2,245.9 |
| `common prefix escape` | 2,381.9 | 2,388.5 | 1,105.9 | 2,401.7 | 2,464.8 | 1,104.9 |
| `common prefix incomplete` | 1,906.1 | 1,915.4 | 1,146.4 | 1,898.4 | 1,916.1 | 1,145.3 |
| `common prefix utf8` | 2,214.7 | 2,226.5 | 1,113.8 | 2,235.2 | 2,338.0 | 1,116.8 |
| `common prefix bytes` | 1,825.8 | 1,842.0 | 1,083.0 | 1,835.1 | 1,845.5 | 1,097.3 |
| `common prefix group` | 3,087.6 | 3,081.5 | 1,153.6 | 3,082.0 | 3,101.3 | 1,157.6 |
| `common prefix optional` | 3,869.9 | 3,880.9 | 1,195.1 | 3,889.7 | 3,938.9 | 1,194.9 |
| `common prefix fixed` | 2,761.9 | 2,768.1 | 1,836.1 | 2,804.3 | 2,895.2 | 1,842.2 |
| `common prefix variable` | 3,951.0 | 3,932.2 | 2,530.5 | 4,110.4 | 3,985.7 | 2,560.8 |
| `common prefix order` | 3,339.3 | 3,330.7 | 1,960.4 | 3,346.0 | 3,332.5 | 1,966.2 |
| `common prefix wide` | 37,157.3 | 37,204.1 | 24,433.7 | 38,314.7 | 38,196.5 | 25,045.6 |
| `common prefix deep` | 104,658.5 | 104,485.9 | 49,720.1 | 106,418.0 | 108,413.2 | 51,300.2 |

All 910 Routing cases were faster over 11 rounds, including the 16 new ones. A 19-round check of the new cases and the alias import group confirmed gains in all 46 cases.

The extension also reduced median time in all 23 dispatch cases and all four controller cases. All 731 HTTP cases improved over seven rounds. The 19-round follow-up confirmed gains in all 66 cases checked.

The [previous Linux run](https://github.com/taciclei/symfony/actions/runs/50635612670/job/156244341947) at `100ca8b630` recorded gains on 893 of 894 Routing cases, all 23 dispatch cases and 730 of 731 HTTP cases. The local follow-up included the two slower Linux cases, `import aliases overlap 1` and `mimeUnknown`. The performance gate remains open.

## Sibling search in the matcher

When inserting `/A/edit` after `/A/news`, `/B`, `/C` and `/D`, the matcher can skip the last three entries and group the two paths starting with `/A/`. An intervening `/(.*)` may match the new route and must keep its position. Moving the new route before it would change the controller selected.

[StaticPrefixCollection](../src/Symfony/Component/Routing/Matcher/Dumper/StaticPrefixCollection.php) calls [Rust](src/routing/prefix_order.rs) once when at least four siblings exist. The adapter borrows the three parallel arrays after checking their lengths and layout. Rust scans backwards from the last sibling, comparing the first byte after the parent prefix. It stops at a possible match, a UTF-8 boundary needing verification or a dynamic route that prevents reordering. PHP applies the full common prefix rules at the returned position, then merges, nests or appends the route as before.

If the prefix lies outside the parent, the arrays contain holes, the entries needed for the search have unexpected types, PHP functions are overridden or execution is observed, PHP retains the original search. Neither the route objects nor the arrays are retained in Rust. For small trees the search stays in the original loop. Zend now fills the two result slots for a common prefix together, reducing the cost of individual comparisons.

### Sibling search checks

- The original 1,709 Routing tests and [12 further cases](tests/RoutePrefixOrderTest.php) passed with both backends before and after preload. They check stable order, repeated paths, literal parents, multibyte and binary input, escaped separators, greedy groups, cached matcher output, method restrictions and route precedence. [Four callback scenarios](integration/route-order-callbacks.php) cover early and late function overrides and unexpected array layouts.
- Forcing the native search to disregard a compatible sibling broke four original cases and ten new cases in both modes. The separate build only changed the implementation.
- Both release and debug builds agreed with PHP on 12,500 generated trees and 50,000 prefix pairs with OPcache disabled, enabled and preloaded. These comparisons include private tree structure and PCRE error state.
- CLI and reused PHP-FPM workers agreed on 23,104 grouping inputs per pass, including 1,216 compiled cache dumps. The checks exercise unordered path families, wildcards, hosts and HTTP methods. All worker requests released the cyclic test objects. Both builds retained zero extra PHP heap bytes over 131,072 iterations after warmup.
- Normal and authoritative Composer loading passed. Forced tracing JIT passed 1,702 HTTP checks with Rust. Both PHP builds reproduced the previously recorded property read count differences. A local PHPStan comparison reproduced the reference diagnostic for the intentional width probe.

### Sibling search timings

The [benchmark](benchmarks/route-prefix-order.php) constructs complete trees, including the cost of creating the collection, inserting the routes and grouping them. The 16 new cases improved over PHP and the previous extension. For smaller trees, the first prototype had higher medians than the previous extension on some existing comparisons. Writing both output slots together reduced that overhead. In a separate 15-round comparison, all 32 cases beat PHP in both modes. Relative to the previous extension, 16 of the 16 new cases improved without preload and 16 with preload. The earlier cases `common prefix fixed` and `common prefix variable` remained slower than the previous extension with preload in that comparison.

The table reports median nanoseconds per tree over 31 rounds on macOS arm64 with PHP 8.5.6. Each round builds as many whole trees as fit in 6,100 insertions. Previous refers to `815de73c9c`. Time saved relative to PHP ranged from 53.2% to 87.8% without preload and 50.4% to 87.8% with preload. Against the previous extension the ranges were 18.0% to 82.8% and 18.4% to 81.7% respectively. All 16 results improved over both baselines in both modes in a second comparison of 21 rounds with 7,000 insertions. The measurements cover cache construction only.

| Case | PHP | Previous | Rust | PHP preloaded | Previous preloaded | Rust preloaded |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `prefix order short` | 5,746.7 | 3,282.8 | 2,691.2 | 5,119.6 | 3,116.6 | 2,541.9 |
| `prefix order eight` | 12,080.8 | 7,527.0 | 4,025.0 | 10,967.4 | 6,883.7 | 3,751.9 |
| `prefix order wide` | 41,852.9 | 27,724.1 | 7,767.8 | 37,279.1 | 24,439.3 | 6,987.8 |
| `prefix order alphabet` | 97,969.9 | 69,455.3 | 11,948.7 | 91,475.1 | 61,258.0 | 11,196.6 |
| `prefix order first` | 46,620.0 | 29,378.6 | 8,663.3 | 42,632.9 | 27,670.7 | 8,002.0 |
| `prefix order middle` | 44,809.0 | 28,364.5 | 8,452.4 | 41,149.3 | 26,585.1 | 7,963.5 |
| `prefix order last` | 42,967.4 | 27,417.1 | 8,351.7 | 39,199.3 | 25,203.9 | 7,943.4 |
| `prefix order parent` | 50,280.4 | 32,189.7 | 9,205.9 | 45,440.7 | 29,852.3 | 8,453.8 |
| `prefix order dynamic` | 42,744.0 | 27,448.6 | 8,659.1 | 39,010.4 | 25,297.7 | 7,797.5 |
| `prefix order barrier` | 47,243.0 | 31,268.7 | 8,057.7 | 42,859.0 | 28,506.4 | 7,502.0 |
| `prefix order group` | 48,405.9 | 31,462.5 | 8,633.8 | 43,378.7 | 28,603.6 | 7,912.0 |
| `prefix order class` | 48,211.5 | 30,565.6 | 8,681.2 | 43,743.0 | 28,501.1 | 7,949.0 |
| `prefix order bytes` | 51,320.9 | 33,120.2 | 9,069.4 | 47,220.3 | 31,054.6 | 8,373.0 |
| `prefix order utf8` | 53,688.0 | 34,074.9 | 9,122.0 | 47,548.9 | 31,036.1 | 8,417.8 |
| `prefix order escape` | 52,776.9 | 32,244.0 | 9,390.9 | 47,695.6 | 31,063.1 | 8,332.0 |
| `prefix order nested` | 64,432.1 | 31,941.7 | 13,738.0 | 58,153.8 | 30,232.0 | 12,012.9 |

All 926 Routing cases improved over PHP in the full 11-round comparison. A 19-round comparison of the new cases, capture defaults and static prefixes confirmed gains in all 46 cases.

All 23 dispatch cases and all four controller cases improved. The seven-round HTTP comparison recorded lower medians in all 731 cases. The 19-round follow-up confirmed gains in all 55 cases checked.

The [previous Linux run](https://github.com/taciclei/symfony/actions/runs/50636664781/job/156247649673) at `815de73c9c` recorded gains on 908 of 910 Routing cases, all 23 dispatch cases and 730 of 731 HTTP cases. The local follow-up included the three slower Linux cases, `capture replace`, `static prefix long` and `bodyForm`. The local medians for those cases were 83.7 ns in PHP and 79.9 ns with Rust, 3,995.9 ns in PHP and 3,731.6 ns with Rust and 119.6 ns in PHP and 100.2 ns with Rust, respectively. The performance gate remains open.

## Cache export for matchers and generators

The [matcher dumper](../src/Symfony/Component/Routing/Matcher/Dumper/CompiledUrlMatcherDumper.php) and the [generator dumper](../src/Symfony/Component/Routing/Generator/Dumper/CompiledUrlGeneratorDumper.php) use the same exporter. For example, an array with integer keys 0, 3 and 4 needs an explicit key only for 3. The next implicit key is 4. The [writer](src/routing/export.rs) tracks the next key separately at each nesting level, preserves insertion order and emits the same escapes for quotes, backslashes, NUL and line feeds. It also reproduces PHP's expression for the minimum signed integer.

The [adapter](src/routing.rs) borrows PHP values only during the call. Packed lists use a slice. Other arrays use Zend iteration, including sparse arrays and binary string keys. The first successful scalar and array calls still resolve the corresponding PHP functions. Later calls can use the native result when those functions are built-ins. An override, an observer, a reference inside an array, a float, a resource or an object takes the PHP path. PHP also handles nesting beyond 32 levels or a literal larger than 1 MiB. The dumper keeps its original exception for objects.

### Cache export checks

- The 1,709 original Routing cases and [18 additional tests](tests/RouteCacheExportTest.php) passed in PHP and with the extension, before and after preload. [Five scenarios](integration/route-export-callbacks.php) check namespaced functions defined at different stages, including late overrides.
- In a separate build, an extra space after a comma broke seven original tests and five additional cases with and without preload. The tests themselves were unchanged.
- The release and debug builds reproduced 32,000 PHP exports with OPcache disabled, enabled and preloaded. A direct probe returned 15,606 native strings and left 16,394 inputs for PHP. The corpus deliberately includes unsupported values. Both builds retained zero extra PHP heap bytes over 131,072 calls after warmup.
- CLI and reused PHP-FPM workers agreed on 23,104 inputs per pass. Each pass wrote and loaded 1,216 pairs of matcher and generator files and checked the resulting matches, aliases, URL bytes and HTTP method restrictions. The original source, the PHP fallback and the extension agreed with and without preload.
- Normal and authoritative Composer loading passed. With forced tracing JIT, all 1,702 HTTP checks passed with the extension. Both PHP builds reproduced two known property read count differences. Local PHPStan reported the same two findings as the pinned source.

### Cache export timings

The [benchmark](benchmarks/route-cache-export.php) measures one call to the shared exporter. These numbers apply to building route caches. They do not measure throughput for a running application. The first implementation allocated a temporary buffer on every call. It lost time on short regular expressions, multibyte and binary strings, integers and flags. A 128-byte inline buffer removed the allocation for small values. Writing booleans and integers directly removed the remaining slowdown on preloaded flags.

The table reports median nanoseconds per export over 31 rounds on macOS arm64 with PHP 8.5.6. Scalar cases used 6,100 calls per round. Array cases used 6,100 divided by the number of top-level entries, rounded down. Previous refers to `7fed030bd6`. Relative to PHP the time saved ranged from 14.2% to 87.6% without preload and 8.3% to 87.3% with preload. Relative to the previous extension the ranges were 13.5% to 87.5% and 8.1% to 87.2%, respectively. A second comparison of 21 rounds with a budget of 7,000 per round confirmed lower medians for all 16 cases against both baselines in both modes.

| Case | PHP | Previous | Rust | PHP preloaded | Previous preloaded | Rust preloaded |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `cache export path` | 125.7 | 121.8 | 82.3 | 129.9 | 130.6 | 90.3 |
| `cache export name` | 121.2 | 125.6 | 82.1 | 125.9 | 126.3 | 90.4 |
| `cache export regex` | 148.1 | 148.9 | 112.5 | 153.8 | 153.8 | 120.6 |
| `cache export multibyte` | 139.9 | 139.5 | 99.0 | 143.8 | 143.3 | 107.2 |
| `cache export binary` | 150.2 | 150.6 | 111.5 | 156.0 | 155.4 | 120.0 |
| `cache export integer` | 82.0 | 81.6 | 68.7 | 85.8 | 86.0 | 76.5 |
| `cache export flag` | 71.6 | 71.0 | 61.4 | 75.5 | 75.4 | 69.3 |
| `cache export long` | 1,605.7 | 1,612.3 | 1,059.2 | 1,625.0 | 1,626.3 | 1,077.5 |
| `cache export ids` | 2,589.2 | 2,570.7 | 321.2 | 2,594.0 | 2,591.7 | 330.7 |
| `cache export sequential` | 461.1 | 460.3 | 105.4 | 468.1 | 470.9 | 121.5 |
| `cache export sparse` | 807.5 | 808.5 | 208.1 | 818.9 | 823.1 | 217.6 |
| `cache export defaults` | 871.9 | 873.4 | 213.6 | 884.5 | 884.8 | 221.5 |
| `cache export entry` | 1,709.1 | 1,712.2 | 346.6 | 1,712.0 | 1,732.7 | 356.7 |
| `cache export matcher` | 28,171.1 | 28,221.0 | 5,031.4 | 28,209.6 | 28,309.5 | 4,990.4 |
| `cache export generator` | 2,384.5 | 2,391.3 | 426.9 | 2,412.6 | 2,409.0 | 422.5 |
| `cache export aliases` | 11,392.1 | 11,394.6 | 1,949.8 | 11,400.3 | 11,453.7 | 1,948.4 |

The full local comparison recorded lower medians on 882 of 942 Routing cases over 11 rounds, including all 16 new cases. A separate 19-round comparison measured all 305 cases in the affected groups and the new group. All 305 improved over PHP, including the 60 that had missed in the first run.

The full local comparison also recorded gains on all 23 dispatch and four controller cases and on 701 of 731 HTTP cases. The 19-round HTTP follow-up included all 30 earlier misses and the four slower Linux cases. It recorded gains on 150 of 150 cases.

The [previous Linux run](https://github.com/taciclei/symfony/actions/runs/50638143234/job/156252213527) at `7fed030bd6` recorded gains on all 926 Routing cases, all 23 dispatch cases and 727 of 731 HTTP cases. The four slower HTTP cases were `early`, `statusCustomForbidden`, `bodyForm`, `parameterDefault`. The performance gate remains open until the results are consistent across runs.

## Collections without host restrictions

The [matcher dumper](../src/Symfony/Component/Routing/Matcher/Dumper/CompiledUrlMatcherDumper.php) used to insert every route into the host prefix tree even when it would discard the entire tree. A collection of 96 routes with no host restrictions now needs one insertion. Keeping that insertion preserves PHP's first binding of the prefix functions. The matcher then uses the complete original collection to group the paths.

The [Rust check](src/routing.rs) reads the current host property of each route and stops at the first nonempty value. It runs only for the standard dumper and collection. The [Zend bridge](src/zend_bridge.c) and Rust reject lazy or derived routes, uninitialized properties, references, overridden functions and observed execution. PHP handles the complete group whenever a check fails. No decision or object is stored between calls. Changing a host between two dumps immediately changes the matcher.

### Host grouping checks

- The full 1,709 Routing tests and [14 further cases](tests/RouteHostTreeTest.php) passed in both backends before and after preload, including on a debug PHP build. They cover empty collections, conflicting routes, priorities, changes between dumps, variable hosts, subclass exceptions and lazy initialization.
- [Four callback scenarios](integration/route-host-tree-callbacks.php) check namespaced overrides at different points and verify native rejection of incomplete objects, property references and subclasses. Replacing the disabled global key helper with a throwing PHP function also preserved the fallback.
- In an isolated build, ignoring host restrictions caused 29 errors and 14 failures in the original suite and four failures in the additional tests. Both modes detected the change.
- CLI and reused PHP-FPM workers agreed on 23,104 inputs per pass, including 1,216 pairs of loaded cache files. Each pair exercised a host change and restoration. The checks include aliases, generated URLs, captured variables and method restrictions. Neither release nor debug retained extra PHP heap bytes over 131,072 iterations after warmup.
- Normal and authoritative Composer loading passed. With forced tracing JIT and preload, one run of the HTTP suite missed a subclass property read in the cache directive test. Six subsequent comparisons against the previous extension passed in both modes. A dedicated warmup reproducer exposed missed reads in both versions and the PHP reference. The regular CI commands passed.

### Host grouping timings

The [benchmark](benchmarks/route-host-tree.php) times complete calls to `getCompiledRoutes()` after the first compilation. It uses 31 rounds on macOS arm64 with PHP 8.5.6. Each round compiles the entire collection as many times as fit in a budget of 3,400 routes. The table shows median nanoseconds per compilation. Previous refers to `9124690ff8`. These results apply to compiling a matcher whose routes have no host restrictions.

The time saved relative to PHP ranged from 35.5% to 65.1% without preload and 35.3% to 65.1% with preload. Relative to the previous extension the ranges were 15.8% to 48.7% and 16.2% to 49.2%, respectively. All 16 cases also improved over both baselines in a second comparison of 21 rounds with a budget of 4,900 routes per round.

| Case | PHP | Previous | Rust | PHP preloaded | Previous preloaded | Rust preloaded |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `host tree pair` | 4,588.7 | 3,604.6 | 2,958.3 | 4,606.4 | 3,623.5 | 2,982.4 |
| `host tree small` | 9,020.1 | 6,728.4 | 4,526.9 | 8,993.7 | 6,636.1 | 4,531.7 |
| `host tree static` | 35,092.6 | 24,484.5 | 13,434.4 | 35,161.8 | 24,611.2 | 13,506.7 |
| `host tree large` | 209,791.7 | 144,278.6 | 74,609.5 | 210,482.1 | 143,194.0 | 74,639.3 |
| `host tree shared` | 67,893.1 | 46,201.7 | 23,685.9 | 67,883.7 | 46,665.1 | 23,684.8 |
| `host tree binary` | 17,632.1 | 12,595.8 | 7,462.7 | 17,736.0 | 12,519.9 | 7,483.9 |
| `host tree utf8` | 35,085.5 | 24,671.4 | 13,469.3 | 35,304.4 | 24,580.2 | 13,491.5 |
| `host tree defaults` | 70,261.0 | 49,119.1 | 26,312.9 | 70,288.9 | 49,433.6 | 26,222.5 |
| `host tree methods` | 52,923.5 | 36,172.3 | 19,491.4 | 52,685.3 | 36,627.7 | 19,436.8 |
| `host tree priorities` | 37,299.1 | 25,480.2 | 14,384.6 | 37,581.8 | 25,609.5 | 14,740.6 |
| `host tree requirements` | 129,342.8 | 66,802.1 | 55,594.3 | 129,147.8 | 66,717.0 | 55,788.3 |
| `host tree optional` | 100,066.0 | 50,302.6 | 42,339.4 | 99,838.9 | 50,174.9 | 42,023.7 |
| `host tree dynamic` | 306,595.9 | 137,412.3 | 113,539.7 | 306,656.1 | 137,042.8 | 113,904.9 |
| `host tree localized` | 52,981.4 | 36,882.7 | 19,674.0 | 52,991.4 | 36,855.2 | 19,806.7 |
| `host tree mixed` | 169,122.6 | 102,874.2 | 78,936.7 | 170,544.0 | 102,232.3 | 79,797.6 |
| `host tree dump` | 358,549.5 | 213,620.3 | 167,853.8 | 359,884.4 | 213,878.9 | 167,267.3 |

The full local run recorded lower medians for 946 of 958 Routing cases, all 23 dispatch and four controller cases and 724 of 731 HTTP cases. In a separate 19-round comparison, all 275 Routing cases in the selected groups improved, including the 12 that had missed in the first run. The HTTP comparison covered the seven earlier misses and the four slower HTTP cases from the [last available Linux run](https://github.com/taciclei/symfony/actions/runs/50638143234/job/156252213527). It recorded gains on 106 of 106 cases. The performance gate remains open.

## Static routes after dynamic patterns

A fixed path may already match an earlier dynamic route. For example, putting `/shop/new` directly into the static table would give it priority over an earlier `/shop/{slug}`. The [matcher dumper](../src/Symfony/Component/Routing/Matcher/Dumper/CompiledUrlMatcherDumper.php) checks the first pattern in PHP. This also binds the namespaced prefix function. From eight earlier patterns onwards, and only if the first prefix is nonempty, it can ask Rust to find the next candidate.

The [Rust scan](src/routing/conflict.rs) reads the prefixes in order as bytes. It stops at the first possible match, including an empty prefix. It neither evaluates regexes nor stores route data. The [adapter](src/routing.rs) borrows PHP strings and returns the position after the last pattern if no prefix matches. Malformed input, an override of `str_starts_with` or observed execution retains the original scan from the second pattern. PHP applies PCRE, host and slash rules, and resumes in order after a rejected candidate.

### Static route verification

- The unchanged 1,709 Routing tests and [21 additional cases](tests/RouteStaticConflictTest.php) passed with both backends, before and after preload, on release and debug PHP. The additional tests check the threshold, priority, empty and binary prefixes, UTF-8 paths, methods, host and path variables, trailing slashes and rejection of the first matching prefix.
- [Callback comparisons](integration/route-conflict-callbacks.php) check namespaced overrides before and after the first invocation, an empty prefix and built-in functions. The PHP and extension traces agreed with OPcache off, on and preloaded.
- An isolated Rust build that skipped all remaining prefixes for a nonempty URL produced two failures in the original suite and 14 failures in the additional suite with and without preload. The unmodified source passed all 110 Rust tests. The same [prefix scan](src/routing/conflict.rs) also passed a standalone Cargo comparison of 38,416 byte sequences against ordered prefix tests without PHP.
- CLI and reused PHP-FPM workers agreed with pinned PHP on 23,104 grouping sequences per pass, including 1,216 pairs of loaded matcher and generator dumps. CLI checks also covered tracing JIT and disabled OPcache. After warmup, 131,072 further iterations showed no increase in PHP memory use on release and debug builds, with and without preload.

### Static route timings

The [benchmark](benchmarks/route-static-conflict.php) measures `groupStaticRoutes()` via reflection on macOS arm64 with PHP 8.5.6 and CLI OPcache. The table shows medians in nanoseconds per grouping over 31 alternating rounds with a budget of 3,400 routes per round. The previous column uses the matcher and release extension from `80517a678e`. Time fell by 18.0% to 71.8% versus pinned PHP and 17.8% to 71.7% versus the previous extension. With preload the ranges were 18.2% to 71.6% and 18.4% to 71.7%. All 16 cases also improved over both baselines in a second run of 21 rounds with a budget of 4,900 routes per round.

| Case | PHP | Previous | Rust | PHP preloaded | Previous preloaded | Rust preloaded |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `static conflict first batch` | 8,304.8 | 8,286.6 | 6,811.7 | 8,341.8 | 8,358.3 | 6,821.5 |
| `static conflict short` | 20,834.5 | 20,805.4 | 13,930.0 | 20,810.1 | 20,974.5 | 13,921.4 |
| `static conflict many` | 109,788.1 | 108,627.4 | 44,296.4 | 108,396.4 | 108,522.6 | 44,390.5 |
| `static conflict large` | 368,725.5 | 366,607.8 | 103,825.9 | 362,524.5 | 363,840.7 | 103,066.2 |
| `static conflict few static` | 17,772.2 | 17,765.5 | 13,762.0 | 17,698.6 | 17,985.4 | 13,807.2 |
| `static conflict many static` | 96,033.3 | 96,044.4 | 54,182.0 | 96,132.0 | 96,188.9 | 54,105.6 |
| `static conflict long` | 52,198.6 | 52,931.2 | 27,006.2 | 52,346.5 | 52,693.8 | 27,199.3 |
| `static conflict unicode` | 38,178.6 | 38,242.3 | 21,570.2 | 38,249.4 | 38,653.6 | 21,673.8 |
| `static conflict binary` | 60,410.4 | 60,680.0 | 29,203.6 | 60,742.9 | 60,654.9 | 29,534.6 |
| `static conflict slash` | 29,398.0 | 29,501.0 | 18,956.9 | 29,385.3 | 29,581.9 | 18,928.9 |
| `static conflict late` | 55,583.3 | 56,196.5 | 29,213.0 | 55,448.9 | 55,871.1 | 29,205.2 |
| `static conflict middle` | 69,474.8 | 69,452.9 | 39,881.6 | 69,381.6 | 69,665.6 | 39,750.0 |
| `static conflict methods` | 59,979.9 | 59,677.1 | 30,039.4 | 59,791.7 | 60,103.4 | 30,157.7 |
| `static conflict host` | 57,584.1 | 57,444.2 | 30,552.1 | 57,433.0 | 58,110.9 | 30,656.2 |
| `static conflict reject` | 50,060.4 | 50,381.2 | 28,125.0 | 50,226.4 | 50,556.9 | 28,056.2 |
| `static conflict priority` | 45,561.9 | 39,123.8 | 22,744.6 | 45,434.5 | 39,461.3 | 22,619.0 |

A separate comparison measured the entire call to `getCompiledRoutes()` on the same collections over 21 rounds. All 16 cases beat pinned PHP with and without preload. Against the previous extension, 13 of 16 medians fell at normal startup and 16 of 16 fell with preload. A direct repeat over 37 alternating rounds with 4,600 routes per round recorded gains on all 16 cases in both modes. Compilation times decreased by 1.1% to 33.7% at normal startup and by 3.1% to 32.1% with preload. These figures measure matcher compilation. They do not measure an HTTP request.

The full local benchmark recorded lower medians for 966 of 974 Routing cases, 23 of 23 dispatch cases, 4 of 4 controller cases and 731 of 731 HTTP cases. In a separate 19-round comparison, 149 of 149 Routing cases in the selected groups improved. The repeat included all eight cases that missed in the first run. The HTTP repeat covered the groups containing slower HTTP workloads from the [last available Linux run](https://github.com/taciclei/symfony/actions/runs/50638143234/job/156252213527). It recorded lower medians for 90 of 90 cases. The component performance gate remains open.

## Compiled matcher entries

The [matcher dumper](../src/Symfony/Component/Routing/Matcher/Dumper/CompiledUrlMatcherDumper.php) produces one row per route. The [native builder](src/routing/entry.rs) handles plain routes without conditions. The first call still runs in PHP so both calls to `array_flip()` can resolve in their original namespace. PHP also handles custom getters, lazy objects, observed calls, function overrides, conditions and unusual restriction lists.

Rust selects the canonical name, builds the method and scheme maps and packs the seven fields. Zend array operations preserve numeric string keys and the last index of a repeated method. The attributes start with `_route`. When `_canonical_route` is set and non-null, its value replaces the name and that key is omitted. Other defaults keep their keys, order, references and object identities. The returned array owns the values and the extension keeps no request data.

The [boundary tests](tests/RouteMatchEntryTest.php) cover 19 cases with 104 assertions. A [callback probe](integration/route-entry-callbacks.php) covers early and late overrides, exceptions and builtin calls. Both PHP and native modes passed the 1,709 original Routing tests with 3,421 assertions before and after preload, including on a debug PHP build. An isolated Rust build that ignored canonical names caused one failure in the original suite and five failures in the additional suite in both modes.

Pinned PHP, the PHP adapter and the extension agreed on 23,104 inputs per run, including 1,216 pairs of matcher and generator dumps. CLI checks covered disabled OPcache, warmed OPcache, preload and JIT. Each FPM run used 64 requests in a single worker. Repeated allocation and release of objects in route defaults showed no further PHP heap growth in the second measurement window.

The two isolated failure checks above use the same OPcache settings as the passing suites. Earlier runs with `opcache.file_update_protection=0` also produced 11 generator errors on the unchanged PHP reference. Those tests rewrite a cache file several times in one process. With the two-second file update protection and `opcache.revalidate_freq=0`, the PHP reference passed and only the expected failures remained in the altered Rust builds.

### Matcher entry timings

The [benchmark](benchmarks/route-match-entry.php) invokes the warmed `compileRoute()` method on macOS arm64 with PHP 8.5.6 and CLI OPcache. Each cell gives median nanoseconds per entry over 31 alternating rounds of 36,000 calls per case. The previous build is `6aa6a64acb`. Time fell by 15.7% to 30.1% against pinned PHP and 15.0% to 27.9% against the previous extension. With preload the ranges were 15.1% to 30.1% and 14.7% to 27.7%. All 16 cases improved against both baselines again over 21 rounds of 54,000 calls in each mode. These numbers measure one step in building the cache. A request using an existing cache skips this step.

| Case | PHP | Previous | Rust | PHP preloaded | Previous preloaded | Rust preloaded |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `matcher entry empty` | 222.1 | 221.5 | 160.3 | 221.5 | 220.9 | 160.3 |
| `matcher entry fixed` | 230.3 | 227.7 | 167.4 | 228.2 | 226.2 | 167.7 |
| `matcher entry dynamic` | 229.3 | 226.6 | 167.8 | 228.3 | 226.6 | 167.8 |
| `matcher entry host` | 221.5 | 221.1 | 160.6 | 221.2 | 221.5 | 160.7 |
| `matcher entry get` | 233.4 | 231.3 | 181.9 | 232.2 | 231.4 | 182.2 |
| `matcher entry post` | 240.2 | 238.3 | 188.8 | 239.5 | 238.3 | 190.1 |
| `matcher entry methods` | 258.9 | 257.5 | 208.7 | 256.9 | 259.6 | 208.4 |
| `matcher entry scheme` | 232.7 | 231.8 | 182.5 | 232.5 | 232.2 | 182.4 |
| `matcher entry both` | 244.0 | 242.8 | 201.6 | 242.4 | 243.3 | 201.4 |
| `matcher entry duplicates` | 273.5 | 273.8 | 224.3 | 274.0 | 275.2 | 224.2 |
| `matcher entry numeric` | 259.2 | 262.3 | 212.8 | 260.4 | 261.0 | 212.5 |
| `matcher entry binary` | 241.4 | 237.8 | 190.5 | 239.5 | 237.5 | 189.7 |
| `matcher entry canonical` | 264.6 | 256.5 | 185.0 | 264.2 | 255.2 | 184.6 |
| `matcher entry localized` | 291.6 | 284.3 | 230.4 | 290.9 | 283.9 | 231.8 |
| `matcher entry defaults` | 246.6 | 245.1 | 189.8 | 246.6 | 244.8 | 189.1 |
| `matcher entry nested` | 259.8 | 257.6 | 218.9 | 259.0 | 257.7 | 219.9 |

The full local benchmark recorded lower medians for 990 of 990 Routing cases, 23 of 23 dispatch cases, 4 of 4 controller cases and 731 of 731 HTTP cases. Separate 19-round comparisons covered the groups containing slower cases in the full run and the [preceding Linux run](https://github.com/taciclei/symfony/actions/runs/50733023280/job/156551375655). Routing improved on 32 of 32 cases in that comparison. HTTP improved on 90 of 90 cases. The component performance gate remains open.

## Cached storefront controllers

The [storefront](mvc-runtime/shop.php) exercises the route caches through Symfony's Router, RouterListener, HttpKernel and ContainerControllerResolver. A compiled PHP service container supplies the controller, Twig environment, Doctrine entity manager, router and request stack. The Composer project has its own vendor directory and lock file. The same application code runs with both backends.

One sequence issues 18 requests to a bilingual product catalog. It creates a record, follows the redirect, edits and deletes it, checks invalid input and checks the list and reads back the changed records. It also checks a rolled-back insert, missing records, unmatched paths, the allowed methods on a 405 and an empty request stack after success and exceptions. Doctrine ORM 3.8.0 uses SQLite and lazy category objects. Twig 3.32.0 renders the relation with inheritance, an include, a filter and HTML escaping. The controller checks that the category starts uninitialized and that rendering loads it.

Each cache phase runs in a new PHP process with a fresh in-memory database. Only generated files cross process boundaries. A counting loader checks that generating the two caches requires one route load, warm startup requires none, changing the French prefix from `/produits` to `/articles` forces one reload and the next startup reuses both rebuilt files. A separate process for each phase also gives Symfony's resource checker a fresh per-process memoization table.

The [comparison](tools/test-cached-controller.py) runs PHP alone, Rust alone and both alternating orders. Four phases and four backend sequences give 288 requests per run. It compares digests of the matcher and generator files and a transcript containing the request, status, body or redirect target, allowed methods or origin of the 404, route name and database rows after each request. The workflow runs it with and without preload. Both modes also passed locally with an authoritative Composer class map. An isolated build that ignored canonical names in Rust failed the controller's route assertion in both modes.

An additional comparison used the pinned PHP sources, the adapters without the extension and the release extension. All three produced identical digests with OPcache disabled, enabled, preloaded, with tracing JIT and with preloaded tracing JIT.

### Storefront timings

The [benchmark](tools/benchmark-cached-controller.py) extracts the pinned Symfony sources and installs the same locked dependencies. It verifies the loaded component paths, cache files, responses and database state. On macOS arm64 with PHP 8.5.6 it alternated fresh PHP processes for 31 rounds. Each process warmed up three times, then measured 54 complete sequences. Times below are medians per sequence of 18 requests. They include loading the warmed route caches, constructing the application services, ORM operations, rendering and verification. Schema creation, seeding, compilation of the container and initial route compilation are outside the timer.

| Startup | Pinned PHP | With extension | Time saved | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| Ordinary startup | 1.606 ms | 1.514 ms | 5.7% | 29/31 |
| Preload | 1.629 ms | 1.617 ms | 0.7% | 21/31 |

The result measures this in-process application with SQLite. The kernel and container still run in PHP. FrameworkBundle, DoctrineBundle, TwigBundle, network latency and production database servers remain outside this check.

## Long cache strings

The [literal writer](src/routing/export.rs) now checks long strings in 64-byte blocks. It combines the results of byte comparisons so the compiler can vectorize the scan. Plain blocks stay together until an escape is needed. Blocks containing a quote, backslash, NUL or line feed use the same escape rules as short strings. When the writer first moves to the heap it reserves space for the closing quote within the existing one MiB limit. Single plain bytes, including short array keys, fit in one append. No PHP bytes are decoded as Unicode.

The [22 additional cases](tests/RouteCacheStringTest.php) make 613 assertions about block edges, binary strings, nested keys, the allocation limit and PHP fallback. All 1,709 original Routing cases and the new tests passed before and after preload with PHP 8.5.6 and a debug build of PHP 8.5.14. A separate Rust build that dropped the first byte of a trailing run failed one original test and all 22 new cases in each mode.

Pinned PHP, the PHP adapters and the extension agreed on 23,104 string cases per run, including 1,216 pairs of matcher and generator dumps. CLI checks covered disabled and warmed OPcache, preload, tracing JIT and preloaded tracing JIT. Each FPM run used 64 requests in a single worker. On release and debug PHP, the PHP heap returned to the warmed baseline after each additional batch of 65,536 and 131,072 exports. This measures the PHP heap only.

### Long string timings

In the [preceding Linux run](https://github.com/taciclei/symfony/actions/runs/50735415132/job/156558786659), `cache export long` took 1,159.0 ns in PHP and 1,384.4 ns with Rust. The table below reports local results for that case and [16 more strings](benchmarks/route-cache-string.php). Each cell is the median in nanoseconds per export across 31 alternating rounds on macOS arm64 with PHP 8.5.6 and CLI OPcache. The budget was 20,500 calls per round, scaled by length for the new cases. The previous build is `70175be23a`.

| Case | PHP | Previous | Rust | PHP preloaded | Previous preloaded | Rust preloaded |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `cache export long` | 1,660.9 | 1,087.4 | 204.6 | 1,678.1 | 1,142.0 | 217.5 |
| `cache string boundary` | 176.8 | 122.5 | 75.0 | 183.8 | 130.7 | 85.6 |
| `cache string local` | 252.7 | 167.2 | 83.4 | 257.5 | 175.6 | 91.0 |
| `cache string spill` | 248.5 | 200.1 | 116.5 | 257.1 | 209.6 | 125.5 |
| `cache string page` | 415.7 | 337.8 | 131.2 | 436.5 | 355.8 | 137.2 |
| `cache string controller` | 511.1 | 423.8 | 215.6 | 533.3 | 433.4 | 221.3 |
| `cache string joined` | 1,009.7 | 803.2 | 298.0 | 1,048.2 | 830.1 | 306.5 |
| `cache string early` | 1,403.6 | 914.0 | 258.2 | 1,410.3 | 925.5 | 266.1 |
| `cache string late` | 1,396.1 | 907.7 | 325.0 | 1,456.4 | 983.1 | 334.2 |
| `cache string binary` | 862.6 | 739.8 | 163.9 | 879.0 | 770.0 | 172.4 |
| `cache string multibyte` | 929.6 | 673.5 | 172.7 | 1,013.9 | 706.3 | 180.9 |
| `cache string line` | 818.1 | 613.4 | 399.9 | 876.1 | 658.6 | 408.0 |
| `cache string path` | 1,651.5 | 1,074.5 | 204.9 | 1,693.8 | 1,087.6 | 212.2 |
| `cache string regex` | 1,553.6 | 1,035.9 | 198.6 | 1,599.9 | 1,088.4 | 206.6 |
| `cache string defaults` | 2,513.2 | 1,646.0 | 259.1 | 2,584.6 | 1,653.4 | 265.5 |
| `cache string localized` | 3,632.2 | 2,391.7 | 335.3 | 3,888.5 | 2,471.3 | 343.6 |
| `cache string large` | 4,779.4 | 3,189.3 | 451.0 | 4,840.5 | 3,227.6 | 445.4 |

For the 16 additional cases, time fell by 51.1% to 90.8% against pinned PHP and 34.8% to 86.0% against the previous extension. With preload the ranges were 51.2% to 91.2% and 34.5% to 86.2%. A second comparison of 21 rounds with a budget of 28,600 calls per round confirmed lower times for all 16 cases against both baselines in both modes. Across all 32 export cases the new extension beat PHP in both runs. Some short values and arrays still measured higher than the previous extension.

The full local comparison recorded lower medians for all 1,006 Routing cases, all 23 dispatch cases, all four JSON controller cases and 730 of 731 HTTP cases. Separate 19-round comparisons repeated the groups containing slower cases locally and on the two preceding Linux runs. Routing improved in 126 of 126 cases. HTTP improved in 101 of 101 cases. The single HTTP miss in the full run was `virtual attribute` (127.1 ns in PHP and 127.6 ns with Rust). An additional 41-round comparison measured 129.8 ns in PHP and 127.3 ns with Rust for that case. These local runs leave the Linux performance check open.

## Route text quoting

The [expression writer](src/routing/expression.rs) builds a byte lookup table at compile time for the characters that PHP escapes with `preg_quote()` when no delimiter is supplied. It copies unchanged spans together, writes each escaped pair in one operation and emits the same four-byte octal escape for NUL as PHP. For text of at least 64 bytes it reserves room for the original length, a quarter more for escapes and 32 bytes for following tokens. This estimate does not limit the output. The PHP binding checks, regular expression engine and public APIs stay unchanged.

[18 additional cases](tests/RouteTextQuoteTest.php) make 12,309 assertions. They compare every byte in paths and hosts at 16 lengths, consecutive punctuation, optional parameters and UTF-8 variable requirements. The original 1,709 Routing tests and all 18 cases passed on PHP 8.5.6 and a debug build of PHP 8.5.14, both with and without preload. Removing the dot from the Rust table in a separate build broke 12 original tests and all 18 new cases in each mode. Dropping the single quote from the cache block scan also broke 20 of the 22 cache string tests.

The pinned PHP sources, current PHP adapters and extension agreed on 23,104 path and host combinations per pass, including 1,216 pairs of matcher and generator dumps. CLI checks covered disabled and warmed OPcache, preload, tracing JIT and preloaded tracing JIT. Each FPM pass used 64 requests in one worker. After warmup, PHP reported no net heap growth over 131,072 native expressions in either build, with or without preload. This measures PHP heap use only.

### Text quoting timings

The [benchmark](benchmarks/route-text-quote.php) calls `RouteCompiler::compile()` on the same route in each timed iteration. It checks PHP's expected pattern before and after the loop. Each cell below is the median in nanoseconds over 41 alternating rounds on macOS arm64 with PHP 8.5.6 and CLI OPcache. Each round used a budget of 11,500 calls per case, scaled by length. The previous extension is `44deb43d97`.

| Case | PHP | Previous | Rust | PHP preloaded | Previous preloaded | Rust preloaded |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `text quote boundary` | 1,003.3 | 1,043.5 | 945.0 | 990.8 | 1,005.9 | 913.3 |
| `text quote short` | 1,118.8 | 1,119.6 | 967.7 | 1,109.6 | 1,108.9 | 983.8 |
| `text quote plain` | 1,775.0 | 1,658.3 | 1,252.1 | 1,744.0 | 1,665.6 | 1,269.1 |
| `text quote path` | 2,410.1 | 2,121.7 | 1,364.2 | 2,420.2 | 2,130.1 | 1,382.4 |
| `text quote dots` | 3,085.8 | 2,676.0 | 2,006.4 | 3,037.0 | 2,665.0 | 2,021.9 |
| `text quote dash` | 3,123.9 | 2,668.4 | 2,013.1 | 3,044.4 | 2,676.4 | 2,019.0 |
| `text quote mixed` | 3,603.6 | 3,118.1 | 2,306.0 | 3,568.3 | 3,120.4 | 2,323.4 |
| `text quote nul` | 3,106.2 | 2,703.5 | 2,056.7 | 3,072.3 | 2,722.7 | 2,070.0 |
| `text quote binary` | 2,777.4 | 2,342.1 | 1,719.8 | 2,738.2 | 2,348.8 | 1,718.2 |
| `text quote slashes` | 2,891.3 | 2,597.5 | 1,869.7 | 2,801.6 | 2,567.7 | 1,875.5 |
| `text quote linked` | 4,314.5 | 3,868.7 | 2,901.8 | 4,306.2 | 3,829.9 | 2,911.0 |
| `text quote unicode` | 2,643.8 | 2,247.8 | 1,632.2 | 2,610.3 | 2,254.7 | 1,636.7 |
| `text quote pattern` | 2,844.2 | 3,063.9 | 2,234.9 | 2,854.9 | 3,013.2 | 2,243.4 |
| `text quote punctuation` | 2,246.5 | 3,496.5 | 1,885.8 | 2,252.2 | 3,466.7 | 1,896.1 |
| `text quote end` | 4,418.1 | 2,400.4 | 1,625.6 | 4,387.8 | 2,402.1 | 1,646.6 |
| `text quote large` | 6,813.6 | 5,634.2 | 3,185.0 | 6,682.0 | 5,653.1 | 3,165.7 |

Time fell by 5.8% to 63.2% against pinned PHP and 9.4% to 46.1% against the previous extension. With preload the ranges were 7.8% to 62.5% and 9.2% to 45.3%. An earlier 31-round run during parallel compilation recorded slower native medians on `boundary` and `plain` without preload. A separate 21-round comparison with 12,000 calls per round also recorded lower medians for all 16 cases against both baselines in both modes.

### Cache scanner on x86-64

The preceding [Linux run](https://github.com/taciclei/symfony/actions/runs/50737163688/job/156564407607) reported lower native medians on 990 of 1,006 Routing cases. Twelve of 16 long cache strings were slower. The [exporter](src/routing/export.rs) now combines the four byte comparisons with bitwise OR. Cross-compiling the isolated exporter with rustc 1.97.1 and optimization enabled showed packed byte comparisons in the x86-64 loop where the previous version had scalar bit tests. The arm64 loop still uses vector comparisons. The standalone Cargo consumer passed 88 tests without PHP, including tests against the same source files for cache export and text quoting.

On arm64, all 32 cache export cases had lower native medians than PHP over 21 rounds with and without preload. Across the existing compiled expression and static prefix cases, the extension beat PHP in all 32 cases without preload and in 31 of 32 with preload. The preloaded exception, `compiled pattern domain`, measured 1,526.3 ns in PHP and 1,380.0 ns with Rust in a separate 27-round check. Actual x86-64 performance needs a Linux run of this revision.

The full comparison on this machine reported lower native medians on 1,011 of 1,022 Routing cases, including all 16 text cases. The extension also recorded lower medians for all 23 EventDispatcher and all four JSON controller cases, and for 728 of 731 HttpFoundation cases. A separate 19-round comparison repeated groups containing slower cases locally and in the two preceding Linux runs. Routing recorded 304 gains out of 309. The slower cases were `parameters regular default`, `parameters regular partial`, `optional path regular root`, `optional path regular custom`, `optional path compiled one`. All 11 slower Routing cases from the full comparison improved on repeat. A further 27-round check of the two URL generation groups recorded 79 gains out of 80, including the five exceptions from the 19-round check. The slower case was `optional path regular changed`. HttpFoundation recorded 147 gains out of 147.

## URL authorities

After resolving scheme requirements and host variables, [UrlGenerator](../src/Symfony/Component/Routing/Generator/UrlGenerator.php) can now ask [Rust](src/routing/authority.rs) for the prefix of an absolute URL or network path. The regular and compiled generators share this path. PHP still resolves host variables and their validation rules, chooses the reference type, reads the base URL and appends the path, query and fragment.

The [Zend adapter](src/zend_bridge.c) checks the standard request context, handlers and property metadata. It caches the two port offsets within the request and reads the current integer values on every call. Subclasses, lazy objects, references, missing values, execution observers and unavailable fields retain the PHP path, including the second getter call when a port differs from the default. No context or generated URL is held across calls.

Network paths omit the scheme but use its port. The writer omits port 80 for HTTP and 443 for HTTPS, preserves the full signed integer range and leaves other schemes without a port. A missing host produces an empty prefix for HTTP, HTTPS or an empty scheme. Other schemes can yield a prefix such as `file://`. The output is bounded at one MiB and PHP handles larger results.

### URL authority compatibility

The original 1,709 Routing tests and [17 additional cases](tests/RouteAuthorityTest.php) with 296 assertions passed in both modes, with and without preload on PHP 8.5.6 and a debug build of PHP 8.5.14. A separate build with the wrong port separator failed two original tests and seven new cases in each mode.

The pinned PHP sources, current PHP adapters and release extension agreed on 23,104 combinations of contexts, reference types and route requirements per CLI and FPM pass. CLI runs covered disabled and warmed OPcache, preload, tracing JIT and preloaded tracing JIT. Each FPM pass used 64 requests in one worker. A separate 240-call comparison covered lazy contexts, proxies, references, missing ports, large hosts, getter order, exceptions and object collection on both PHP builds. PHP heap use returned to its warmed level after another 131,072 calls. The standalone Cargo example runs this writer without PHP. Its 92 tests include the one MiB limit and extreme port values.

### URL authority timings

The [benchmark](benchmarks/route-authority.php) generates a URL through the public PHP API and checks the expected string before and after each timed loop. The table gives median nanoseconds per URL over 41 alternating rounds of 9,700 calls on macOS arm64 with PHP 8.5.6 and CLI OPcache. The previous extension is `0dc3eaaef7`. The plain cases measure absolute paths that do not need an authority.

| Case | PHP | Previous | Rust | PHP preloaded | Previous preloaded | Rust preloaded |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| `authority regular http` | 804.3 | 734.5 | 723.0 | 774.4 | 715.3 | 694.8 |
| `authority regular https` | 800.8 | 748.7 | 717.0 | 765.8 | 708.6 | 689.1 |
| `authority regular port` | 866.5 | 791.5 | 731.7 | 830.9 | 772.3 | 705.9 |
| `authority regular secure` | 866.1 | 796.9 | 732.4 | 837.1 | 772.8 | 706.8 |
| `authority regular ipv6` | 1,213.8 | 1,140.9 | 1,063.4 | 1,182.6 | 1,109.1 | 1,035.6 |
| `authority regular network` | 793.3 | 725.4 | 724.9 | 756.9 | 697.4 | 683.0 |
| `authority regular network port` | 860.3 | 789.0 | 744.6 | 828.0 | 759.4 | 701.7 |
| `authority regular custom` | 782.4 | 717.5 | 719.9 | 756.3 | 694.1 | 692.2 |
| `authority regular no scheme` | 767.7 | 703.3 | 711.4 | 740.6 | 678.7 | 683.4 |
| `authority regular no host` | 729.3 | 667.4 | 705.8 | 709.4 | 652.7 | 674.3 |
| `authority regular required` | 896.5 | 812.2 | 753.0 | 864.7 | 780.9 | 718.5 |
| `authority regular blog` | 904.6 | 938.2 | 885.1 | 852.9 | 883.5 | 830.6 |
| `authority regular tenant` | 1,194.5 | 1,099.1 | 1,050.0 | 1,154.2 | 1,049.3 | 999.5 |
| `authority regular query` | 1,326.5 | 1,059.4 | 1,033.0 | 1,285.2 | 1,033.3 | 1,010.2 |
| `authority regular fragment` | 1,384.2 | 1,066.1 | 1,045.4 | 1,316.5 | 1,041.9 | 1,020.2 |
| `authority regular plain` | 729.5 | 669.7 | 675.8 | 698.3 | 646.0 | 649.8 |
| `authority compiled http` | 709.6 | 589.6 | 575.3 | 691.1 | 599.3 | 583.8 |
| `authority compiled https` | 698.1 | 590.4 | 568.3 | 687.0 | 595.3 | 580.1 |
| `authority compiled port` | 759.4 | 651.2 | 585.2 | 748.9 | 657.2 | 598.1 |
| `authority compiled secure` | 769.1 | 649.7 | 584.7 | 751.1 | 661.6 | 596.2 |
| `authority compiled ipv6` | 1,116.9 | 980.4 | 915.5 | 1,098.2 | 987.8 | 918.2 |
| `authority compiled network` | 696.4 | 581.7 | 573.4 | 670.0 | 584.6 | 573.7 |
| `authority compiled network port` | 764.1 | 649.4 | 593.7 | 739.2 | 647.7 | 595.6 |
| `authority compiled custom` | 688.1 | 573.9 | 572.8 | 671.2 | 582.3 | 579.0 |
| `authority compiled no scheme` | 674.3 | 560.2 | 563.4 | 657.4 | 570.2 | 572.7 |
| `authority compiled no host` | 632.0 | 520.8 | 555.2 | 624.3 | 540.7 | 561.0 |
| `authority compiled required` | 801.9 | 662.6 | 602.3 | 781.1 | 669.2 | 606.8 |
| `authority compiled blog` | 807.3 | 784.7 | 735.8 | 773.5 | 769.9 | 717.1 |
| `authority compiled tenant` | 1,117.5 | 954.4 | 896.8 | 1,078.7 | 932.1 | 880.1 |
| `authority compiled query` | 1,366.9 | 902.9 | 882.0 | 1,314.9 | 917.9 | 896.0 |
| `authority compiled fragment` | 1,273.1 | 913.1 | 892.8 | 1,231.8 | 924.7 | 903.0 |
| `authority compiled plain` | 630.4 | 521.1 | 527.1 | 619.4 | 531.6 | 535.6 |

The extension beat pinned PHP in all 32 cases with and without preload. Compared with the preceding extension, medians fell in 25 and 26 cases respectively. Nonstandard ports benefit from avoiding repeated getter calls. Empty hosts can cost more than in the previous extension. A separate 25-round comparison confirmed all 32 gains in both modes. The first 21-round comparison recorded 30 gains without preload and 31 with preload.

The full local comparison recorded 1,052 lower native medians out of 1,054 Routing cases, including all 32 new cases. The slower cases were `optional path regular mixed` and `optional path regular root`. All 23 EventDispatcher, four JSON controller and 731 HttpFoundation cases had lower native medians. The 19-round follow-up covered groups with slower cases in the full run or either preceding Linux run. Rust had lower medians for all 218 Routing cases and 54 of 55 HTTP cases. The exception, `virtual expression`, took 251.0 ns in PHP and 251.3 ns with Rust. A separate 41-round run measured 252.4 ns in PHP and 248.7 ns with Rust.

## Optional segments and context parameters

For a path such as `/news/{page}` with a default of `1`, both [generators](../src/Symfony/Component/Routing/Generator/UrlGenerator.php) can avoid building a merged array. After checking parameter coverage and reading the request context once, [Rust](src/routing/generation.rs) looks up the explicit value, then the context value, then the default. It returns the literal path when the segment can be omitted. When a value needs rendering, it selects the existing PHP array that contains it. PHP still validates the segment and handles logging, URL encoding, query parameters and fragments.

The comparison uses the bytes of the string representation. A default of `1` matches `"1"` but differs from `"01"` and `"1e0"`. A null override still takes priority. Important segments remain visible. Objects, references that need conversion, custom token metadata and host variables retain the PHP behavior. The generator keeps temporary context values alive and falls back to the original merge when replacing a temporary object could trigger its destructor.

All 1,709 original Routing cases and [24 additional cases](tests/RouteOptionalContextTest.php) with 397 assertions passed on both backends, including debug PHP and preload. Disabling context lookup in a separate extension broke one original case and eight additional cases with and without preload. CLI and FPM agreed with the pinned PHP sources on 23,104 combinations per run. CLI also agreed with OPcache disabled and with tracing JIT. After 1,024 warmups, Zend reported no increase in live bytes over 131,072 iterations of three native selections on both PHP builds and in both preload modes.

### Context parameter timings

On macOS arm64 with PHP 8.5.6, the [comparison](benchmarks/route-optional-context.php) used eight unrelated context keys and both generators. The columns give median nanoseconds per call across 31 rounds of 8,100 calls. The previous extension is `ab39cc68f4`. All 24 cases improved over both baselines in both modes.

| Case | PHP | Previous | Rust | PHP preloaded | Previous preloaded | Rust preloaded |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| regular root | 837.1 | 866.9 | 744.3 | 810.2 | 806.8 | 693.0 |
| regular default | 925.3 | 939.9 | 777.3 | 883.0 | 876.4 | 711.5 |
| regular identical | 935.3 | 927.9 | 771.7 | 890.1 | 872.3 | 721.2 |
| regular null | 956.5 | 886.7 | 755.5 | 862.0 | 853.5 | 714.7 |
| regular changed | 1,191.0 | 1,139.5 | 1,132.0 | 1,153.7 | 1,098.5 | 1,047.8 |
| regular overridden | 934.0 | 938.3 | 814.7 | 905.9 | 873.4 | 746.9 |
| regular cast | 950.3 | 907.8 | 780.5 | 889.3 | 878.6 | 746.4 |
| regular explicit | 1,238.8 | 1,151.7 | 1,126.9 | 1,161.4 | 1,108.1 | 1,073.7 |
| regular important | 1,130.1 | 1,092.5 | 1,035.4 | 1,074.6 | 1,042.4 | 985.8 |
| regular important override | 1,148.1 | 1,114.3 | 1,095.9 | 1,088.6 | 1,053.6 | 992.2 |
| regular unicode | 1,058.0 | 960.1 | 798.2 | 1,017.8 | 920.1 | 767.4 |
| regular query | 1,458.6 | 1,176.9 | 1,025.6 | 1,396.3 | 1,131.8 | 971.4 |
| compiled root | 780.2 | 713.9 | 581.3 | 739.2 | 695.0 | 583.1 |
| compiled default | 859.5 | 760.8 | 626.0 | 806.1 | 754.5 | 603.5 |
| compiled identical | 841.5 | 771.9 | 620.9 | 813.0 | 764.8 | 603.1 |
| compiled null | 815.1 | 735.8 | 618.2 | 779.3 | 733.6 | 606.0 |
| compiled changed | 1,105.0 | 1,012.6 | 958.0 | 1,057.2 | 992.8 | 931.1 |
| compiled overridden | 839.1 | 785.5 | 635.5 | 824.7 | 752.4 | 629.9 |
| compiled cast | 849.8 | 762.2 | 630.0 | 823.8 | 756.3 | 638.0 |
| compiled explicit | 1,099.0 | 996.1 | 971.4 | 1,064.7 | 987.3 | 942.5 |
| compiled important | 1,062.3 | 948.1 | 900.8 | 1,004.6 | 931.0 | 873.4 |
| compiled important override | 1,064.2 | 950.4 | 879.5 | 1,013.1 | 938.2 | 876.2 |
| compiled unicode | 955.1 | 806.5 | 650.5 | 933.4 | 798.4 | 650.8 |
| compiled query | 1,534.8 | 1,031.8 | 864.9 | 1,449.0 | 1,004.4 | 853.6 |

The full local run found lower medians in 1,078 of 1,078 Routing cases, 23 of 23 dispatch cases and 4 of 4 controller cases over eleven rounds. The seven-round HTTP run found gains in 731 of 731 cases. The repeat included the groups with slower Linux cases. Over 19 rounds, 268 of 268 Routing cases and 130 of 130 HTTP cases improved over PHP.

## Method decisions after matching

[UrlMatcher](../src/Symfony/Component/Routing/Matcher/UrlMatcher.php) and [TraceableUrlMatcher](../src/Symfony/Component/Routing/Matcher/TraceableUrlMatcher.php) can now finish a match in [Rust](src/routing/matcher.rs) after projecting path and host attributes. On a regular route with the expected slash and no condition or scheme restriction, the [method check](src/routing/acceptance.rs) accepts HEAD on GET routes and compares custom methods byte for byte. An empty list accepts any method. When a method fails, both matchers use the same PHP branch as before so the order and keys of the allowed methods stay intact.

The first successful match still calls PHP's final `array_replace`. The two matchers bind their calls independently. Observers, overridden requirements or attribute hooks, custom routes, lazy objects and unusual method lists use the existing PHP checks. The trace still records the path, name, level and reason for each candidate. The scheme and method comparisons also run in a standalone Cargo consumer without PHP.

All 1,709 original Routing cases and [16 new cases](tests/RouteMatchRequirementsTest.php) with 258 assertions passed with and without preload on release and debug PHP. Forcing a wrong native method decision in a separate build broke 29 original cases and three new cases in each mode. The comparison with pinned PHP covered 23,104 combinations of paths, hosts, methods, schemes, allowed methods and traces per CLI and FPM pass. CLI also agreed with OPcache disabled and with tracing JIT. Six namespace binding sequences agreed in each of three OPcache modes. After 1,024 warmups, Zend reported no increase in live bytes over 131,072 iterations of three decisions per iteration on both PHP builds with and without preload.

### Match and trace timings

The [comparison](benchmarks/route-match-requirements.php) used 31 rounds of 8,100 calls on macOS arm64 with PHP 8.5.6. Times are median nanoseconds per call. All 24 cases improved on PHP and the previous extension `8ba142be12` both with and without preload.

| Case | PHP | Previous | Rust | PHP preloaded | Previous preloaded | Rust preloaded |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| regular root | 1,078.0 | 910.1 | 865.6 | 1,038.6 | 926.9 | 813.9 |
| trace root | 1,228.2 | 1,091.0 | 1,009.0 | 1,225.4 | 1,055.8 | 992.6 |
| regular fixed | 1,144.1 | 958.4 | 888.1 | 1,127.9 | 952.6 | 864.0 |
| trace fixed | 1,277.0 | 1,128.7 | 1,071.3 | 1,269.4 | 1,124.8 | 1,056.1 |
| regular variable | 1,324.7 | 1,040.6 | 936.3 | 1,291.8 | 1,021.4 | 955.4 |
| trace variable | 1,442.2 | 1,238.0 | 1,152.6 | 1,451.9 | 1,198.3 | 1,136.6 |
| regular head | 1,287.4 | 1,044.5 | 935.5 | 1,276.5 | 1,035.1 | 957.8 |
| trace head | 1,484.2 | 1,207.3 | 1,180.6 | 1,478.2 | 1,214.7 | 1,101.6 |
| regular explicit head | 1,130.1 | 955.4 | 865.0 | 1,141.9 | 982.7 | 862.0 |
| trace explicit head | 1,353.5 | 1,118.9 | 1,030.9 | 1,295.7 | 1,133.6 | 1,011.6 |
| regular custom | 1,133.9 | 961.1 | 857.1 | 1,094.6 | 929.9 | 855.0 |
| trace custom | 1,303.3 | 1,099.0 | 1,029.1 | 1,239.6 | 1,118.7 | 1,019.8 |
| regular host | 1,253.8 | 1,253.2 | 1,171.8 | 1,244.6 | 1,224.9 | 1,100.7 |
| trace host | 1,400.1 | 1,352.2 | 1,284.1 | 1,412.9 | 1,388.1 | 1,266.6 |
| regular tenant | 1,507.9 | 1,364.9 | 1,274.9 | 1,488.8 | 1,385.3 | 1,253.2 |
| trace tenant | 1,663.1 | 1,533.9 | 1,425.7 | 1,657.3 | 1,528.1 | 1,440.3 |
| regular slash | 1,159.8 | 979.0 | 904.5 | 1,172.9 | 971.5 | 920.6 |
| trace slash | 1,320.0 | 1,169.5 | 1,133.2 | 1,316.5 | 1,150.1 | 1,077.5 |
| regular one rejection | 1,896.6 | 1,573.0 | 1,420.8 | 1,935.5 | 1,542.0 | 1,383.1 |
| trace one rejection | 2,282.2 | 1,948.6 | 1,826.2 | 2,261.0 | 1,900.2 | 1,789.1 |
| regular several rejections | 4,239.3 | 3,257.6 | 2,949.3 | 4,265.4 | 3,240.5 | 2,915.4 |
| trace several rejections | 5,341.4 | 4,246.2 | 4,004.6 | 5,327.0 | 4,205.6 | 3,995.0 |
| regular host rejections | 4,930.0 | 4,299.3 | 4,028.9 | 4,978.0 | 4,364.7 | 4,004.8 |
| trace host rejections | 5,800.1 | 5,093.4 | 4,938.9 | 5,660.9 | 5,091.9 | 4,966.0 |

The full local comparison found lower medians in 1,100 of 1,102 Routing cases, 23 of 23 dispatch cases and 4 of 4 controller cases over eleven rounds. The slower cases were `optional path regular two`, `optional path regular provided`. The seven-round HTTP run found gains in 730 of 731 cases. The slower case was `virtual attribute`. The repeat included groups with slower local or Linux cases. Over 19 rounds, 268 of 268 Routing cases and 130 of 130 HTTP cases improved over PHP.

In a separate comparison of all 48 optional paths with 31 rounds of 9,500 calls, 48 cases improved over PHP without preload and 48 with preload. The two slower cases from the first run, `optional path regular two` and `optional path regular provided`, measured 915.9 ns in PHP and 804.3 ns with Rust and 1,089.3 ns in PHP and 1,060.6 ns with Rust respectively without preload. With preload they measured 893.5 ns in PHP and 785.4 ns with Rust and 1,054.7 ns in PHP and 1,032.8 ns with Rust. A separate 41-round comparison measured `virtual attribute` at 128.3 ns in PHP and 127.2 ns with Rust.

The [storefront](tools/benchmark-cached-controller.py) compared all cache files, responses and database results over 31 alternating rounds of 54 runs of the 18-request sequence. The median time per sequence was 1.791 ms in PHP and 1.655 ms with Rust (7.6% less time, 27 of 31 rounds faster). With preload it was 1.716 ms in PHP and 1.673 ms with Rust (2.5% less time, 19 of 31 rounds faster). These are local results with a PHP kernel and container.

## Request context

[RequestContext::fromRequest()](../src/Symfony/Component/Routing/RequestContext.php) reads the host, scheme, security and port with one native call. They use the same code and caches as the separate `Request` accessors. Behind a trusted proxy, this call checks the peer once and reads each forwarded header once ([measurements](HTTP_FOUNDATION.md#repeated-reads-behind-a-proxy)). PHP keeps the base URL, path, method and query string. It writes them without the setters, which only a subclass can override. This part also applies without the extension.

The accessors and setters run as before for subclasses of either class, a missing or non-integer port, and any request that the native reader declines, such as one with an untrusted host.

The [added tests](tests/RequestContextNetworkTest.php) cover ports, a trusted proxy, overridden methods and a refused host. A local comparison of 300,000 random requests with the PHP accessors found no difference. About 7% of them used the grouped read, and about half ended with the same exception on both sides. In a small FrameworkBundle application, handling a request took 23.1 to 25.1 µs, against 23.9 to 26.3 µs before, in three alternating rounds on macOS arm64.

## Class names for attribute routes

[AttributeFileLoader::findClass()](../src/Symfony/Component/Routing/Loader/AttributeFileLoader.php) finds the class that a controller file declares. The original code splits the whole file into tokens first. [Rust](src/routing/class_name.rs) reads the file up to the class declaration and stops there.

The original code still reads files with a variable, a heredoc, a closing tag or an unusual name before the declaration, files without a namespace, and files without a class.

A local comparison with the original method found no difference in the 13,303 PHP files under `src`. Rust read 9,424 of the 9,554 that declare a class. It also found no difference in 5,000,000 random or changed files, of which Rust read about 1,540,000.

Minimum times on an Apple silicon machine for a directory of 300 controllers with two routes each, with the classes already loaded:

| Step, in ms | PHP | Extension |
| --- | ---: | ---: |
| Load the directory | 14.13 | 8.64 |
| Find the classes | 9.62 | 4.21 |
| of which reading the files | 3.95 | 3.92 |

Symfony caches the routes, so this gain applies when they are built.

## Complete URL generation

[CompiledUrlGenerator::generate()](../src/Symfony/Component/Routing/Generator/CompiledUrlGenerator.php) first asks [Rust](src/routing/generator.rs) for the whole URL. Before, PHP called Rust for up to a dozen small steps, which saved 8 to 29% of the time of the original.

Rust answers in two places, because an exception must have the same trace as before:

- `symfony_rust_route_link()` runs first. It never calls PHP code, so it can refuse at any time. It handles scalar values, with numbers that have decimals, relative paths and encoded slashes, localized routes, defaults, hosts, required schemes, fragments, nested query parameters, `_query` and requirements. It also tells that no route has this name.
- [`symfony_rust_route_render()`](src/routing/rendering.rs) runs at the start of `UrlGenerator::doGenerate()`. It also serves the generator that reads a `RouteCollection`, and the subclasses that override `generate()` or `doGenerate()`. It handles objects and reports the errors. It looks for every reason to refuse before the first `__toString()`, because PHP would call that method again. PHP throws the exception or calls the logger. Rust stops with "Recursion detected" when the values of an object are nested more than 4,000 levels deep, where PHP goes on until its stack is full.

These functions replace seventeen small steps inside `doGenerate()`. The original code remains below the call, and costs what it did in Symfony when the extension is absent.

A requirement is read by [a few simple rules](src/routing/pattern.rs), and otherwise by the [matcher of the paths](src/routing/program.rs), for example `Requirement::DATE_YMD`. Rust calls `preg_match()` itself when neither is certain.

PHP still generates the URL in these cases:

- the first URL of each request, so that PHP binds its functions as before;
- the context overrides one of its getters;
- a function of the namespace replaces the one that PHP calls;
- an object together with a value that is a reference, because the object can change that value;
- a null value for the host, an array for a variable of the path, or a table that the dumper did not write;
- a generator that reads a `RouteCollection` runs each part of `doGenerate()` in PHP once.

`Router::generate()` asks Rust directly too. Rust reads the generator of the router when the class inherits the standard `getGenerator()`, and leaves the call to PHP otherwise.

Median time of one call on macOS arm64 with PHP 8.5.6 and OPcache, in ns, over 5 alternating runs. "Before" is the extension without this change:

| URL | Original Symfony | Before | Now |
| --- | ---: | ---: | ---: |
| Static path | 681 | 533 | 226 |
| One slug | 1,023 | 929 | 358 |
| Two parameters | 1,318 | 1,155 | 404 |
| Localized route | 1,086 | 996 | 363 |
| Two query parameters | 1,285 | 916 | 331 |
| Absolute URL | 1,051 | 926 | 325 |

A host, another scheme, a fragment, `_query`, nested or numbered query parameters and assertions first stayed in PHP. Some of these URLs then took longer than without the extension. Lowest time of 9 alternating runs, in ns:

| URL | Original Symfony | Before | Now |
| --- | ---: | ---: | ---: |
| Explicit `_query` | 1,383 | 1,550 | 375 |
| Nested query | 1,382 | 1,386 | 377 |
| Fragment | 1,808 | 1,554 | 405 |
| Host with a variable | 1,230 | 1,178 | 353 |
| Fixed host | 747 | 782 | 202 |
| Required scheme | 735 | 640 | 201 |
| Requirement with an assertion | 917 | 932 | 338 |

Median instructions of one call on macOS arm64 with PHP 8.5.6 and OPcache. "Before" is the last published extension, and "without" is this code without the extension:

| Call | Original Symfony | Before | Without | Now |
| --- | ---: | ---: | ---: | ---: |
| No parameter | 9,560 | 3,820 | 9,188 | 3,025 |
| One number | 14,076 | 4,776 | 13,617 | 4,033 |
| Object in the path and in the query | 19,317 | 18,758 | 18,878 | 13,293 |
| Number with decimals | 18,628 | 17,313 | 18,198 | 6,856 |
| Relative path | 19,431 | 16,115 | 19,060 | 4,946 |
| Nested query | 22,727 | 6,289 | 22,331 | 5,524 |
| Date | 15,290 | 16,862 | 14,817 | 4,423 |
| Nested query, subclass of the generator | 22,590 | 24,091 | 22,149 | 5,469 |
| One number, from a `RouteCollection` | 15,149 | 13,453 | 15,073 | 8,241 |
| Missing parameter | 15,085 | 15,604 | 14,848 | 15,013 |
| Invalid number | 19,591 | 20,431 | 19,289 | 18,499 |
| Invalid date | 20,711 | 22,790 | 20,412 | 18,504 |
| Invalid value with an encoded slash | 21,101 | 22,714 | 20,808 | 20,712 |
| Unknown route | 7,464 | 8,690 | 7,509 | 7,513 |

Some calls still cost more than in the original:

- an unknown route: 0.7%, and 0.6% without the extension;
- a `_query` that is not an array: 25%, and 20% from a `RouteCollection`;
- a forbidden host when the requirements are not checked: 12%;
- a deprecated alias: 0.7%, and 5 to 6% when the generator or the context is a subclass;
- a context that overrides a getter: 1 to 3%, and up to 25% more than before this change;
- a requirement with a back reference: 2.5%;
- an object together with a reference among the parameters: 5 to 8%;
- an error that goes to the logger: 1 to 6%, against 7% before;
- without the extension, errors and queries of a generator that reads a `RouteCollection`: up to 1.2%.

With PHP-FPM, the first URL of a request costs 0.9 to 1.5% more than in PHP, against 17 to 21% before. Two URLs cost 9 to 20% less. Errors gain little or nothing there. A request with one error costs 1.5 to 2.3% more than in PHP. With two missing parameters it costs 10% more, with two invalid values 5% and with two unknown routes 3%, because Rust reads the classes for the first time. With five, the difference is 5%, -2% and 4%.

The effect on a request depends on its number of URLs. With the pages of Symfony Demo in one process, which contain 33 to 75 URLs, requests took 2.5 to 6.8% less time than before. In a JSON API that generates at most one URL per request, the difference was about 2% at most.

Every link in these pages is the same with and without the extension. A comparison of 2.88 million random calls with the original source found the same URLs, exceptions, warnings and PCRE state. Rust answered about 302,000 of them. The [first tests](tests/RouteFullGenerationTest.php) and the [tests of the cases above](tests/RouteUrlTest.php) run on both backends. For these cases, another comparison of 350,000 random routes found no difference in the URLs, exceptions, warnings, log messages and PCRE state. Rust answered about 67,000 of them. A later comparison of about 298,000 URLs found none either. It also covers a host without a variable, which leaves `preg_last_error()` as it is.

## Complete path matching

[CompiledUrlMatcher::match()](../src/Symfony/Component/Routing/Matcher/Dumper/CompiledUrlMatcherTrait.php) first asks [Rust](src/routing/recognition.rs) for the whole result: the parameters of the route, the allowed methods, a redirection or the absence of a route. PHP still throws the exceptions, and it still calls `redirect()`.

Symfony compiles the routes into a few long expressions. PCRE reads them well, but preparing its call and its array of captures costs more than the match itself. A [small matcher](src/routing/program.rs) in Rust runs the same expressions. It reads only the syntax that the dumper writes with common requirements: literals, classes, groups, alternatives, greedy, lazy and possessive repetitions, assertions and anchors. It answers for ASCII paths of at most 2,048 bytes. For any other expression or path, Rust calls `preg_match()` itself and goes on with its result. The expressions of a worker are compiled once from their text, up to 256 expressions, 32 KB each and 256 KB in total. Rust finds them again by the address of their text, and compares the text itself when PHP can free it. The requirements that need this matcher count too. PCRE runs the next ones. The routes of an expression share the elements that they start with, such as a host or a first variable, so the last of 120 routes costs about as much as the first one. When many searches of an expression still take a lot of steps, Rust leaves it to PCRE until the end of the worker.

Rust returns null before any effect, and the original code runs, in these cases:

- a route of the table has a condition;
- the context overrides a method that this match needs: `getMethod()`, `getScheme()`, `getHost()` for a table with hosts, or `setScheme()` for a redirection to another scheme;
- the matcher uses the trait again with its own properties;
- a function of the namespace replaces the one that PHP calls;
- a row of the table is not what the dumper writes.

PHP also matches the paths of a table with hosts when the matcher overrides `mergeDefaults()`, and the requests whose method starts with a digit.

`preg_match()` can report a warning, and the handler of the application can then change the matcher or its context. Rust keeps its own references to the tables and to the values of the context during that call. A [test](tests/RouteRecognitionLimitsTest.php) covers this, and the expressions that only PCRE may read.

Median instructions of one call on macOS arm64 with PHP 8.5.6 and OPcache, with the routes of Symfony Demo. "Before" is the extension without this change. The router and the exceptions are included:

| Path | Original Symfony | Before | Now |
| --- | ---: | ---: | ---: |
| `/en` | 9,071 | 7,981 | 4,618 |
| `/en/blog/` | 11,553 | 11,409 | 5,503 |
| One slug of 56 characters | 13,938 | 12,676 | 8,440 |
| `/en/admin/post/1/edit` | 11,481 | 10,223 | 6,643 |
| `/en/login` | 12,691 | 11,601 | 5,096 |
| No route | 26,304 | 25,721 | 12,092 |

This table comes from the first version of this change. The router of the same pages now generates the URL of the blog in 2,786 instructions, against 4,780 before.

The first match of a worker also compiles the expression. With the table of Symfony Demo already loaded, it takes 1.64 million instructions with OPcache and 1.59 million without, against 3.73 and 3.77 million in PHP. An earlier version of this page gave 1.68 million. Another measurement without OPcache found 3.61 million, which this one does not reproduce.

With PHP-FPM, the first match of each request takes 9 to 23% fewer instructions than in PHP.

The pages of Symfony Demo take 0.3 to 2.2% fewer instructions than with the extension before this change, and the same URLs, status codes and contents. This page first claimed up to 2.5%.

A table with a condition costs 1% more than before this change, a context that overrides `getMethod()` 6%, and the tables after the first 64 expressions 2%. They stay 8 to 12% below the original. When the context overrides `getHost()` and the table has hosts, some paths cost up to 7% more than in the original.

`UrlMatcher` and `TraceableUrlMatcher`, which read a `RouteCollection`, had one body for both backends. It cost 4 to 8% more than the original without the extension. The original body is back, and the one with Rust has its own method. The difference is now at most 1.3% without the extension, and at most 3% more than before with it. It stays 4 to 21% below the original with the extension.

A first comparison of 240,000 random calls with the original source mostly tested PCRE, because one process read hundreds of tables and kept only 64 expressions. It was therefore done again with 320 processes that read 25 tables each: 100,000 paths and 100,000 URLs. Longer processes added 625,000 calls, 137,500 of them without the extension. They include subclasses of the matchers, of the generators and of the context, objects that throw or change the context, circular references, errors and loggers. The results, exceptions, messages, traces, warnings, calls of overridden methods and PCRE errors were the same. The traces were compared without the internal functions, `doMatch()` and the private methods that call Rust: an exception thrown by `__toString()` no longer shows `str_replace()` or `array_walk_recursive()` below it. The [tests of the paths](tests/RouteRecognitionTest.php) and [of the errors and objects](tests/RouteRenderingTest.php) run on both backends.

A second comparison then changed parameters through references during a conversion, replaced the context from an object, nested objects deeply, and used values without a text such as NAN and streams. It found conversions that ran twice, a lost deprecation for a null host and references that were no longer shared. [Tests](tests/RouteRenderingLimitsTest.php) cover them. One difference remains: when a function of the namespace is declared after the first call, Rust and PHP can disagree on the calls that already use it.
