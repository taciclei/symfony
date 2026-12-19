# Routing

## Route collection priorities

[RouteCollection::all()](../src/Symfony/Component/Routing/RouteCollection.php) asks [Rust](src/routing.rs) to order the current route map whenever priorities are present. The same method serves iteration, imports and matchers. Collections with no priorities still return the stored map immediately. The public class, mutators, aliases, defaults, pattern handling, loaders, matcher and generator remain in PHP.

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
