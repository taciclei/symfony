# Config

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
