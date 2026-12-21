# Config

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
