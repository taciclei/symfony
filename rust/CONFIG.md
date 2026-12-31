# Config

## Resource cache metadata and freshness

[ResourceCheckerConfigCache](../src/Symfony/Component/Config/ResourceCheckerConfigCache.php) writes the same serialized metadata that PHP reads on the next request. The [Rust conversion](src/config/tracking.rs) prepares a separate representation for the JSON file. It adds the tracking prefix to class names and strips property visibility prefixes in the same order as PHP. The lengths count bytes, including embedded NULs. Unchanged data can be borrowed. PHP retains serialization, JSON encoding, file writes, timestamps and OPcache invalidation.

The first eligible write binds both namespaced `preg_replace_callback` calls at their original PHP sites. A namespace override, changed PCRE limits, an outstanding PCRE error or an unusual length uses the original expressions.

[Freshness checks](src/config.rs) run after PHP has read the metadata and its timestamp. The Rust traversal follows the order of the resources. It supports the standard skipping checker, the self-checking checker, or a skipping checker followed by a self-checking checker. An object with no supporting checker remains fresh.

| Observation | Behavior |
| --- | --- |
| Skipped type | Continue without reading the freshness cache |
| Cached true | Continue with the next resource |
| Cached false | Stop immediately and return false |
| Missing decision or custom string conversion | Return to the PHP loop before making any callback |
| User checker, iterator, or unsupported order | Preserve PHP dispatch and exception order |

The lookup uses the existing PHP cache for files, existence checks, classes, reflection and Composer metadata. A short key fits in 256 bytes of stack storage. Longer keys share a growable buffer during a scan. The timestamp is formatted once, including negative values. PHP handles cache population, directory and glob checks, and filesystem access. No Rust cache holds application objects or freshness decisions across requests.

[Nine additional tests](tests/ConfigTrackingTest.php) check raw and JSON metadata, repeated objects, timestamp changes, checker order and exceptions. The [integration runner](tools/test-event-dispatcher-integrations.py) calls the native helpers directly, including cached false, absent entries and PCRE fallback.

### Metadata timestamps during a clock rollover

The [cache writer](../src/Symfony/Component/Config/ResourceCheckerConfigCache.php) subtracts the build duration from the metadata timestamp. This preserves the build start in the filesystem clock even when PHP and the filesystem disagree. If the second changes after the metadata rename but before reading the PHP clock, the duration can include one second absent from the file timestamp. A route created just before the build can then look newer than the cache.

When the build spans whole seconds and the file timestamp is behind the PHP reading, the writer samples the filesystem clock again with `touch()` and recomputes the duration. Same-second builds keep their existing write path. Symfony still backdates only metadata, checks file content for same-second edits and discards unsupported timestamp changes.

The [clock regression check](integration/config-metadata-clock.php) delays the first clock read after the rename into the next second. It verifies that the cache is fresh and a same-second content edit invalidates the file resource. Before this change the freshness check failed on PHP and the extension in both preload modes. After the change all four passed. An independent run forced this delay during route editing in the [MVC pilot](mvc-runtime/shop.php). The following PHP process reused the regenerated caches without reloading the routes in all four configurations.

The [preload failure on Linux](https://github.com/taciclei/symfony/actions/runs/50939461463/job/157252079607) had the same unexpected route load during reuse. The job did not capture filesystem timestamps, so the exact cause of that run is unknown.

All 783 Config tests and 1,396 assertions matched before and after this change in PHP and native mode with and without preload. The 454 metadata examples and 3,584 freshness checks also matched pinned PHP on regular and debug builds with and without preload and JIT.

The write benchmark remains sensitive to concurrent filesystem work. Across 15 rounds of 24 writes per backend, the extension used 5.91% more user CPU time than pinned PHP without preload and 4.82% less with preload. A longer comparison used 100 writes per round. Median elapsed time per write was 2.927 ms against 3.464 ms in PHP without preload and 2.628 ms against 2.499 ms with preload. The previous extension measured 3.554 ms and 2.707 ms respectively in the same rounds. These measurements do not establish a consistent advantage over PHP for writes.

### Resource cache measurements

Run the [benchmark](benchmarks/config-resources.php) with a release build and the test runtime installed.

```sh
python3 rust/tools/benchmark-json-controller.py --config-resources --rounds 11 --iterations 2400 --report-only
```

The table reports median user CPU time in nanoseconds per operation on macOS arm64 with PHP 8.5.6. Each of 21 rounds rotated pinned PHP (`42c5c3beed`), the previous extension (`c1b87693d6`) and the current extension. The time columns use warm OPcache without preload. Each percentage compares with pinned PHP in the corresponding mode. Each round measured 1,800 conversions, 180 reads or 18 writes per case. The first six rows isolate conversion. Other rows exercise the public API with 24 resources and include filesystem access.

| Operation | PHP | Previous extension | Current extension | Reduction | Reduction with preload |
| --- | ---: | ---: | ---: | ---: | ---: |
| Empty array | 446 | 445 | 157 | 64.84% | 65.06% |
| One file | 903 | 906 | 563 | 37.60% | 36.91% |
| Public fields | 9,989 | 10,029 | 3,837 | 61.59% | 61.35% |
| Private fields | 60,202 | 60,283 | 34,649 | 42.45% | 41.91% |
| Nested objects | 72,136 | 71,928 | 50,679 | 29.74% | 30.36% |
| 128 files | 56,720 | 56,736 | 38,014 | 32.98% | 31.14% |
| Skip all | 30,106 | 29,678 | 24,083 | 20.00% | 18.03% |
| Skip by class | 30,233 | 31,067 | 24,339 | 19.50% | 18.48% |
| 24 fresh files | 38,300 | 38,428 | 27,472 | 28.27% | 28.75% |
| Stale first file | 24,822 | 24,611 | 23,800 | 4.12% | -1.76% |
| 24 existence checks | 44,583 | 44,728 | 33,300 | 25.31% | 26.13% |
| Write cache | 289,944 | 282,389 | 280,222 | 3.35% | 2.67% |

The longer checks isolate two sources of variation.

- Reusing a stack buffer and formatting the timestamp once reduced the cost of a cached failure. Over 21 rounds of 48,000 checks, the first stale entry in a list of 24 took 239 ns against 518 ns in PHP. With preload it took 232 ns against 508 ns. This comparison excludes reading the file and reconstructing the PHP objects. With all 24 entries fresh, the checker loop used 72.25% less CPU time, or 72.44% less with preload.
- The command above measured lower wall time in 11 of 12 cases. A complete write took 5.21% longer. In 21 further rounds of 1,100 reads and 110 writes, writing used 3.15% less user CPU time without preload and 1.24% less with preload. Elapsed time fell by 6.42% without preload and rose by 2.53% with preload. The stale read used 2.25% and 1.90% less CPU time but took 3.17% and 0.10% longer, respectively. Filesystem workloads ran alongside other checks. The filesystem timings still leave the Config performance requirement open.

The [MVC pilot](mvc-runtime/shop.php) with Doctrine ORM, Twig and SQLite measured the complete extension under concurrent load. Over 21 alternating rounds of 41 batches, median time for 18 requests fell from 6.160 to 5.647 ms without preload and from 6.095 to 5.523 ms with preload. These figures do not isolate the contribution of Config.

### Resource cache verification

The standalone converter matched 1,798 PHP results. A separate comparison covered 454 metadata cases and 3,584 freshness cases across 24 CLI runs with release and debug binaries, OPcache, JIT and preload variations. Each PHP-FPM worker handled 12 requests with 4,038 cases and two garbage collection checks per request. The pinned source, PHP fallback and extension agreed with and without preload.

All 783 unchanged Config cases passed. Changing the tracking prefix in an isolated build caused two original Config tests and two new tests to fail in each preload mode.

## Directory and glob resources

[DirectoryResource](../src/Symfony/Component/Config/Resource/DirectoryResource.php) and [GlobResource](../src/Symfony/Component/Config/Resource/GlobResource.php) walk whole directory trees to tell if a cache is fresh. The [Rust walks](src/config/directory.rs) read entries in the same order and create no PHP object per file.

- A directory check stops at the first entry newer than the cache. It returns only the entries modified in the same second, which PHP then hashes. It checks links without following them.
- A glob hash lists the visible files that match, following links. Iterating over the resource stays in PHP, which returns a file object for each path.

PHP walks the tree itself when a directory cannot be read, a path exceeds 1,000 bytes, `open_basedir` or a custom stream wrapper applies, or the pattern is not compiled yet.

The [added tests](tests/ConfigDirectoriesTest.php) run on both backends. A local comparison of 12,000 checks on 3,000 random trees, with broken links, loops, hidden files and unreadable directories, found no difference.

The table gives the best of nine passes over the HttpKernel sources in each of two alternating runs, on macOS arm64 with PHP 8.5.6. System calls account for most of the remaining time.

| Operation | PHP, ms | Rust, ms |
| --- | ---: | ---: |
| Directory check | 2.30 | 1.80 to 1.87 |
| Directory check with a pattern | 2.36 | 1.84 to 1.93 |
| New directory resource | 2.35 | 1.85 to 1.86 |
| Glob hash | 3.02 | 1.93 to 1.94 |
| Glob hash with a pattern | 3.13 to 3.21 | 2.10 to 2.11 |
| New serialized glob | 5.09 to 5.40 | 3.98 to 3.99 |

## Class resources

[ReflectionClassResource](../src/Symfony/Component/Config/Resource/ReflectionClassResource.php) lists the files that declare a class, its interfaces, parents and traits, without the vendor directories. [Rust](src/config/class_files.rs) reads these relations from the loaded classes in the same order and checks each file once. PHP still computes the class signature and handles files behind a stream wrapper.

The [added tests](tests/ConfigClassFilesTest.php) run on both backends. A local comparison of 7,820 cases on the classes of ten components found no difference. The average fell from 3.2 to 1.4 µs per class. The time of a complete container build did not change measurably.

## Value normalization and prototypes

[ArrayNode](../src/Symfony/Component/Config/Definition/ArrayNode.php) applies XML remapping before handing the fields to [Rust](src/config.rs). Each known field uses its own type rules and ordered [equivalences](src/config/normalization.rs). For example, two rules can change null to false and then false to the string `off`. An unknown key can be retained in its original position, dropped, or sent back to PHP for a diagnostic with spelling suggestions.

[PrototypedArrayNode](../src/Symfony/Component/Config/Definition/PrototypedArrayNode.php) shares the leaf checks across a list or map. Native operations cover unkeyed list appends, repeated defaults, normalization and finalization for ordinary leaves. For example, with `id` configured as a removable key, `[['id' => '01', 'value' => 3]]` becomes `['01' => 3]`. A numeric key such as `'2'` becomes an integer. PHP still checks the minimum size after finalization.

- A repeated default is computed once, including when a factory returns an object.
- Zend updates the prototype name only after a successful scan. On a duplicate key, invalid type, custom method, dynamic placeholder or closure, PHP runs the original loop from the beginning. This preserves the failing name and callback order.
- The first eligible keyed row binds `array_keys()` at its PHP call site. A namespaced override continues to run in PHP. Per-request caches hold class layouts and binding flags.
- Appending an empty list preserves the left array cursor. Finalizing a nonempty array with an exhausted cursor reproduces the separation triggered by the first PHP assignment.
- Recursive merges, cloned value prototypes, nontrivial key removal and custom validation still use PHP. The native scan retains neither application objects nor pointers to input values across requests.

[Ten additional tests](tests/ConfigNormalizationTest.php) cover the public behavior. The [integration runner](tools/test-event-dispatcher-integrations.py) also checks the five native entry points and the return to PHP. A local comparison used 21,912 cases on pinned PHP, the adapters alone and the extension. The results agreed on PHP 8.5.6 and debug PHP 8.5.14 in all four JIT and preload combinations. Reused PHP-FPM workers matched on 262,944 observations per backend and preload setting. Extra probes checked namespaced functions defined before and after first use, property hooks, lazy prototypes and referenced names.

### Value normalization measurements

Run the [18 cases](benchmarks/config-values.php) from the repository root with the release extension built and the test runtime installed.

```sh
python3 rust/tools/benchmark-json-controller.py --config-values --iterations 3200 --rounds 11 --report-only
```

The table shows median user CPU time in nanoseconds per call on macOS arm64 with PHP 8.5.6. Each of 21 rounds rotated pinned PHP (`42c5c3beed`), the previous extension (`b25eb8ec4b`) and the current extension over 3,200 iterations. The three time columns use warm OPcache without preload. Both percentages compare with pinned PHP in the corresponding mode. Wide cases use 24 fields. The public case calls `normalize()` on a scalar array. Prototype cases use public methods.

| Operation | PHP | Previous extension | Current extension | Reduction | Reduction with preload |
| --- | ---: | ---: | ---: | ---: | ---: |
| Empty array | 253 | 258 | 248 | 2.10% | 1.98% |
| One variable | 965 | 971 | 472 | 51.09% | 49.25% |
| Variables | 13,575 | 13,628 | 1,721 | 87.32% | 87.55% |
| Scalars | 13,672 | 14,018 | 1,821 | 86.68% | 87.25% |
| Booleans | 13,955 | 14,000 | 1,896 | 86.42% | 86.61% |
| Strings | 18,426 | 18,447 | 1,933 | 89.51% | 89.20% |
| Keep unknown fields | 2,361 | 2,418 | 1,067 | 54.83% | 52.12% |
| Drop unknown fields | 1,639 | 1,580 | 651 | 60.31% | 58.35% |
| Half unknown | 8,474 | 8,592 | 1,507 | 82.21% | 81.56% |
| Sparse integer keys | 13,325 | 13,282 | 1,717 | 87.12% | 87.29% |
| Public normalization | 17,103 | 15,866 | 3,167 | 81.49% | 82.25% |
| Prototype list | 20,304 | 18,055 | 1,716 | 91.55% | 91.53% |
| Prototype map | 19,312 | 18,333 | 2,730 | 85.86% | 86.05% |
| Rows keyed by id | 28,897 | 25,905 | 2,673 | 90.75% | 90.66% |
| List append | 1,893 | 1,889 | 1,266 | 33.10% | 31.79% |
| Repeated defaults | 1,544 | 1,586 | 708 | 54.11% | 55.41% |
| Named defaults | 2,073 | 2,149 | 954 | 53.97% | 55.69% |
| Prototype finalization | 15,320 | 15,056 | 849 | 94.46% | 94.49% |

All 18 cases had lower user CPU medians than pinned PHP and the previous extension in both modes. The separate wall-clock benchmark above ran 11 alternating rounds under concurrent load. Its reductions ranged from 3.05% to 95.20%. The smallest change was the empty input, which returns an empty PHP array immediately after XML remapping. Treat such small differences as sensitive to noise. A [later measurement](#arraynode-fallback-and-object-lifetime) revisits empty finalization.

The full extension ran 18 cached MVC requests in 4.205 ms versus 4.635 ms on pinned PHP without preload (19 of 21 rounds faster), and 4.278 ms versus 4.601 ms with preload (14 of 21). Each round timed 41 batches. These local results include Doctrine and Twig in PHP and all earlier extension work. They do not measure a cold rebuild of the configuration cache.

## Defaults and finalization

[ArrayNode](../src/Symfony/Component/Config/Definition/ArrayNode.php) uses the [Rust traversal](src/config.rs) for `getDefaultValue()` and `finalizeValue()`. The two operations follow different [rules](src/config/defaults.rs). For example, if `port` has a declared default of 8080, collecting defaults includes it. Finalization checks whether a required option is missing before applying any default. A present null goes through validation for that child.

| Child | Collect defaults | Finalize a missing key | Finalize a present key |
| --- | --- | --- | --- |
| Optional with no default | Omit | Omit | Validate |
| Optional with a default | Insert | Insert | Validate |
| Required with a default | Insert | Let PHP report the missing key | Validate |
| Array with `addIfNotSet` | Collect its defaults | Collect its defaults unless required | Finalize its children |

The traversal reads children in declaration order. On first insertion, Zend creates a fresh result or copies the input. Existing keys retain their order. Static defaults preserve object identity. A float child accepts an integer and keeps its original type. Scalar checks distinguish false and zero from an empty string.

Only exact standard child classes with recognized property layouts are eligible. The extension caches property offsets for a request and reads the current values on each call. It discards partial results before returning control to PHP when a child needs a factory, overridden method, custom validator, deprecation, reference write, placeholder resolver or specialized validation. PHP also handles invalid types, numeric bounds, enum validation, prototypes and subtrees beyond 32 native levels. The depth limit applies to a single Rust call. Existing PHP applications can still use deeper trees.

[12 additional tests](tests/ConfigDefaultsTest.php) cover required defaults, nested values, references, closures, overrides, placeholders and collection of cycles. The [integration runner](tools/test-event-dispatcher-integrations.py) checks native results and expected returns to PHP directly. A separate build that omitted declared defaults failed five original Config tests and seven new cases in both preload modes.

All 783 original Config tests and 1,396 assertions passed on ordinary and debug PHP with both backends and both preload settings. A local comparison matched 9,984 cases across 24 CLI runs including JIT. Another 1,152 cases covered property hooks, child method calls and depths through 33. Reused PHP-FPM workers agreed on 119,808 observations per backend and preload setting, with two cycle collections on every request.

### Default value measurements

Run the [benchmark](benchmarks/config-defaults.php) after building the release extension and installing the test runtime.

```sh
python3 rust/tools/benchmark-json-controller.py --config-defaults --iterations 3200 --rounds 11 --report-only
```

The table reports median user CPU time in nanoseconds per operation on macOS arm64 with PHP 8.5.6 without preload. The runs rotated three backends over 21 rounds of 3,200 iterations. The percentages compare with pinned PHP (`42c5c3beed`) in the corresponding preload mode. The previous extension was `9673f84ac2`. The wide cases use 24 children. The nested cases group those children into four sections. The last row calls public `finalize()` on a mix of supplied and missing values.

| Operation | PHP | Previous extension | Current extension | Reduction | Reduction with preload |
| --- | ---: | ---: | ---: | ---: | ---: |
| Collect, no children | 143 | 142 | 139 | 2.41% | 2.62% |
| Collect one default | 349 | 351 | 271 | 22.36% | 22.58% |
| No declared defaults | 2,627 | 2,823 | 706 | 73.14% | 74.25% |
| All declared | 6,129 | 6,245 | 1,421 | 76.82% | 73.43% |
| Half declared | 4,550 | 4,528 | 1,124 | 75.29% | 72.37% |
| Explicit null defaults | 6,033 | 6,171 | 1,622 | 73.12% | 72.33% |
| Nested defaults | 7,550 | 7,472 | 2,026 | 73.17% | 72.40% |
| Finalize, no children | 152 | 152 | 164 | -7.82% | -6.85% |
| One missing child | 428 | 427 | 281 | 34.33% | 24.57% |
| No defaults or input | 5,149 | 5,139 | 845 | 83.59% | 82.68% |
| Apply all defaults | 8,380 | 8,207 | 1,856 | 77.86% | 76.55% |
| All supplied | 18,412 | 18,288 | 1,373 | 92.54% | 92.22% |
| Half supplied | 13,718 | 13,685 | 1,799 | 86.88% | 85.49% |
| Nested sections | 17,531 | 17,565 | 2,446 | 86.05% | 85.38% |
| String values | 17,225 | 17,243 | 1,242 | 92.79% | 92.72% |
| Numeric values | 24,653 | 24,445 | 1,339 | 94.57% | 94.17% |
| Public finalization | 14,088 | 14,144 | 2,062 | 85.36% | 83.44% |

The initial wall-clock run over 11 alternating rounds measured lower medians on 16 out of 17 cases. The exception was protected finalization without children. It took 162.66 ns compared with 150.81 ns on pinned PHP. Several branch and loop variants still cost more than the original empty loop. The adapter reads the child property once, including on classes with a property hook. The performance gate for Config remains open.

For the cached MVC pilot, the full extension reduced median wall time per batch of 18 requests from 5.566 ms to 5.333 ms without preload and from 4.763 ms to 4.462 ms with preload. The pilot ran 21 rounds of 41 batches under concurrent load. It includes Doctrine and Twig in PHP. These measurements do not isolate configuration processing during a cold build.

### ArrayNode fallback and object lifetime

The PHP adapter now keeps the three fallback loops in private methods.
An empty list of children or XML rules returns the input after one property read.
For nonempty input, the extension can return directly without allocating the PHP loop variables in that frame.
The fallback receives the caller's local result by reference.
This allows PHP to destroy a replaced object before it invokes the next child, even when the application supplied a temporary array.

[Four additional tests](tests/ConfigLifetimeTest.php) check destructor order during finalization, XML remapping and merging, and count reads through property hooks.
Passing the local result by value in an isolated copy failed the three lifetime tests.
Reading the children twice in another copy failed the hook test.
The complete Config suite matched across PHP and the extension, with and without preload on release and debug PHP.
All 9,984 defaults and finalization cases and 4,352 XML and merge cases agreed across 32 local comparisons including JIT.

On macOS arm64 with PHP 8.5.6, the 35 cases in the defaults and array benchmarks used less median user CPU time than pinned PHP in both modes over 17 rotating rounds of 8,000 iterations.
Compared with the previous adapter (`6d6faded31`), 29 cases improved without preload and 28 with preload.
A longer comparison used 31 rounds of 144,000 iterations for each of the two smallest finalization cases.
The table gives median user CPU nanoseconds per operation.

| Children | Preload | Pinned PHP | Previous adapter | Current adapter | Reduction from PHP |
| --- | --- | ---: | ---: | ---: | ---: |
| None | Off | 146.22 | 158.39 | 138.26 | 5.44% |
| None | On | 148.03 | 161.42 | 142.63 | 3.65% |
| One | Off | 414.78 | 311.66 | 264.86 | 36.14% |
| One | On | 419.26 | 316.88 | 271.03 | 35.35% |

The separate wall-clock comparison across 17 alternating rounds measured lower medians in all 35 cases.
Finalization without children fell from 151.49 ns to 142.88 ns.
The [filesystem measurements](#resource-cache-measurements) still leave the Config performance requirement open.

## XML remapping and merging

[ArrayNode](../src/Symfony/Component/Config/Definition/ArrayNode.php) uses [Rust](src/config.rs) to apply XML rules in declaration order. Each rule reads the result of the preceding rule. Zend creates a working copy on the first write. If a later rule requires PHP, the extension discards the copy and the original loop receives the untouched input.

Given the rule `item` → `items`, a non-null plural takes precedence. A missing or null singular leaves the input alone. The [shape decision](src/config/arrays.rs) uses the current array key, just like `Processor::normalizeConfig()`.

| Singular value with no plural | Result under `items` |
| --- | --- |
| `'alpha'` | `['alpha']` |
| `[]` | `[[]]` |
| `['id' => 1]` | `[['id' => 1]]` |
| `[-3 => 'alpha']` | `[-3 => 'alpha']` |

The first call that needs an unloaded `Processor` still runs the application autoloader. PHP binds the namespaced `key()` at the original call site. The [integration probe](integration/config-xml.php) compares autoload order, function calls and output across seven registration scenarios. The extension also leaves malformed rules, unusual processors, reference writes and observable destruction to PHP.

For a deep merge, Rust distinguishes an absent key from a key containing null. It adds permitted new values, overwrites eligible extra values and appends `enabled` when `auto_enable` requires it. A new child array can have its own auto-enable rule. PHP runs recursive merges, overridden attribute getters, property hooks and exceptions. The adapter declines a merge before any of those calls. No PHP objects survive in Rust across requests.

[Eleven additional tests](tests/ConfigArraysTest.php) cover ordering, cursors, references, child calls, exceptions and object lifetimes. The original Config suite still runs with PHP and the extension on ordinary and debug builds, with and without preload. A local differential run compared 4,352 cases in 24 CLI configurations, including JIT. A separate run checked 4,096 combinations of integer, string and binary keys. Reused PHP-FPM workers matched 52,224 observations per backend and preload mode, including two cycle collections per request.

### XML and merge measurements

Run the [array benchmark](benchmarks/config-arrays.php) with the test runtime and release extension.

```sh
python3 rust/tools/benchmark-json-controller.py --config-arrays --iterations 6400 --rounds 11 --report-only
```

The following macOS arm64 measurements use PHP 8.5.6. Each row reports median user CPU nanoseconds per operation without preload over 21 rotating rounds of 6,400 iterations. The two percentages compare the extension with pinned PHP (`42c5c3beed`) in the corresponding mode. The previous extension was `4fce59c591`. The public operations include Symfony's validation. Other rows call the protected methods through a subclass.

| Operation | PHP | Previous extension | Current extension | Reduction | Reduction with preload |
| --- | ---: | ---: | ---: | ---: | ---: |
| No rules | 146 | 147 | 147 | -0.86% | -2.66% |
| Missing singular | 200 | 202 | 187 | 6.55% | 6.58% |
| 24 missing singulars | 1,678 | 1,683 | 517 | 69.19% | 69.23% |
| Scalar | 464 | 465 | 335 | 27.64% | 27.80% |
| List | 477 | 481 | 301 | 36.91% | 37.39% |
| Associative array | 514 | 517 | 342 | 33.40% | 33.07% |
| Empty array | 512 | 514 | 342 | 33.22% | 33.10% |
| Existing plural | 392 | 392 | 279 | 28.68% | 28.33% |
| Chained rules | 747 | 750 | 414 | 44.59% | 44.51% |
| 24 XML rules | 9,149 | 9,075 | 4,168 | 54.44% | 53.97% |
| Public normalization | 1,420 | 1,276 | 1,166 | 17.93% | 17.00% |
| Merge with empty input | 244 | 242 | 245 | -0.32% | 4.74% |
| One new key | 380 | 379 | 374 | 1.48% | 4.41% |
| 24 new keys | 2,232 | 2,188 | 1,297 | 41.88% | 41.52% |
| 24 existing keys | 3,334 | 3,331 | 2,069 | 37.94% | 37.98% |
| Auto-enable | 537 | 538 | 440 | 18.01% | 20.33% |
| Mixed keys | 2,916 | 2,932 | 1,804 | 38.15% | 41.84% |
| Public merge | 2,648 | 2,647 | 1,705 | 35.62% | 35.89% |

The wall-clock run over 11 alternating rounds showed a lower median on 17 of the 18 workloads. The exception was the PHP guard for a node without XML rules, at 147.96 ns versus 145.91 ns for the pinned loop. The explicit empty-array comparison beat the first guard in both CPU runs, while still reading a hooked property only once. An empty merge was 0.78 ns slower without preload and faster with preload. Neither empty operation has a demonstrated consistent speedup. The component performance gate remains open.

The isolated negative check inverted list detection and the policy on existing extra keys. It broke 11 original Config cases and five new tests, both with and without preload. The test sources stayed unchanged during that check.

The cached MVC pilot measured the full extension across 21 rounds of 41 batches. The median for 18 requests fell from 4.570 ms to 4.135 ms without preload and from 5.082 ms to 4.734 ms with preload. This test includes PHP Doctrine and Twig. It measures the hot application path under concurrent load and cannot isolate the cost of building configuration.

## Array keys and wrapped options

[ArrayNode::preNormalize()](../src/Symfony/Component/Config/Definition/ArrayNode.php) uses [Rust](src/config.rs) for two operations. It normalizes keys before the node reads `wraps_arrays_into`, then partitions options if a wrapper is needed. Applications can override the attribute lookup. PHP still calls it at the original point, checks for an explicit wrapper and applies XML sibling rules.

The [key rules](src/config/keys.rs) compare the proposed key with the entire original input. The check includes keys with null values. It is independent of insertion order.

| Input | Normalized keys |
| --- | --- |
| `cache-dir` | `cache_dir` |
| `cache-dir` and `cache_dir` | Both names stay unchanged |
| `cache-dir_name` | `cache-dir_name` |
| `a--b` | `a__b` |
| Integer `-3` | String `_3` unless `_3` already exists |

The conversion operates on bytes. It preserves embedded NULs, invalid UTF-8 and nested array keys. Like PHP's by-value loop, it reads through references at the current level. Zend owns the output and retains object identity. Clean packed lists and unchanged single string keys can reuse their input when the cursor, next integer index and reference cells allow it.

For a node with an `items` child, a `title` sibling and `wraps_arrays_into` set to `items`, the input `['title' => 'Cart', 'item-id' => 3]` produces `['items' => ['item_id' => 3], 'title' => 'Cart']`. Rust visits the input once, writing the wrapper first and preserving order in both groups. PHP handles reference cells during grouping, unusual wrapper types and execution observers.

The original PHP calls bind namespaced functions on first use. In particular, the second `str_contains` and `str_replace` can first run on different inputs. The extension tracks those sites per request and leaves overrides in PHP. The [function probe](integration/config-functions.php) registers overrides at five different points and compares both the output and call sequence.

## Validation

The [integration runner](tools/test-event-dispatcher-integrations.py) includes the original Config suite with `--config`. The [preload script](integration/config-preload.php) loads `ArrayNode` and `PrototypedArrayNode` alongside the core classes. The normal and preloaded CI comparisons check the backend, test identities, assertion counts and skip states. To run locally after installing the integration runtime and building the release extension, set `extension` to its path.

```sh
python3 rust/tools/test-event-dispatcher-integrations.py --config --extension "$extension"
python3 rust/tools/test-event-dispatcher-integrations.py --config --preload --extension "$extension"
```

All 783 original cases and 1,396 assertions passed locally with both backends on release and debug PHP. [Ten new tests](tests/ConfigKeysTest.php) exercise null collisions, negative indices, references, cursor and append behavior, XML siblings, overridden attributes and a tree of prototyped children. An isolated build that replaced dashes with periods failed two unchanged `ArrayNodeTest` cases and eight additional cases both with and without preload.

A local comparison matched 1,536 cases across 24 CLI runs with pinned PHP, the PHP adapter and the extension, varying debug mode, JIT and preload. A further 3,200 cases included numeric wrappers and append indices inside groups. Reused PHP-FPM workers agreed on 18,432 observations per backend and preload setting and released two object cycles on each request.

## Changed directory

`DirectoryResource::isFresh()` compares the time of the directory itself in PHP, which already has it after `is_dir()`. A changed directory no longer needs another system call. A function of the namespace named `filemtime` keeps the previous path.

## Measurements

Run the [key benchmark](benchmarks/config-keys.php) with the test runtime and release extension.

```sh
python3 rust/tools/benchmark-json-controller.py --config-keys --iterations 4400 --rounds 11 --report-only
```

Local runs on macOS arm64 with PHP 8.5.6 compared the pinned revision (`42c5c3beed`), the preceding extension (`86920d4f72`) and the new extension. The table reports median user CPU nanoseconds per operation without preload over 21 rotating rounds. Both reductions compare against pinned PHP in the corresponding preload mode. Most cases call `preNormalize()` through a subclass. The last case exercises the public `normalize()` path.

| Input | PHP | Previous extension | Current extension | Reduction | Reduction with preload |
| --- | ---: | ---: | ---: | ---: | ---: |
| Empty | 231 | 231 | 228 | 1.67% | 0.86% |
| Single unchanged name | 362 | 359 | 293 | 18.97% | 18.45% |
| Single renamed key | 513 | 515 | 481 | 6.16% | 5.70% |
| Plain names | 2,377 | 2,399 | 1,132 | 52.39% | 48.38% |
| Dashed names | 6,932 | 6,939 | 3,161 | 54.40% | 54.29% |
| Mixed separators | 2,805 | 2,820 | 1,076 | 61.63% | 58.99% |
| Collisions with null | 8,127 | 8,139 | 2,890 | 64.44% | 62.98% |
| Packed list | 3,180 | 3,181 | 316 | 90.06% | 89.77% |
| Sparse indices | 2,796 | 2,802 | 900 | 67.81% | 65.58% |
| Negative indices | 8,083 | 8,028 | 5,245 | 35.11% | 36.49% |
| Binary keys | 6,432 | 6,414 | 2,566 | 60.11% | 61.49% |
| Long names | 27,790 | 27,843 | 17,968 | 35.34% | 37.77% |
| Grouped options | 8,591 | 8,590 | 4,281 | 50.17% | 50.35% |
| Grouping only | 1,580 | 1,590 | 1,274 | 19.34% | 15.23% |
| XML siblings | 8,892 | 8,814 | 4,477 | 49.65% | 48.62% |
| Public normalization | 9,931 | 9,932 | 5,931 | 40.27% | 40.43% |

The first prototype was 4.92% slower than PHP for one unchanged name. Avoiding a fresh allocation for a clean single entry removed that regression. The empty case only saved a few nanoseconds without preload. Such differences are within timing noise. A separate wall-clock comparison over 11 alternating rounds showed lower medians for 16 of 16 cases.

The [cached MVC pilot](tools/benchmark-cached-controller.py) ran 21 rounds of 41 batches with 18 requests per batch. Median wall time went from 4.540 ms to 4.061 ms without preload and from 4.381 ms to 3.982 ms with preload. These local measurements under concurrent load cover the full extension and a warm cache. They cannot isolate the cost of configuration processing during a cold build.
