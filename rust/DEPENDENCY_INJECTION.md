# DependencyInjection runtime and compilation

## Clearing service graphs

[ServiceReferenceGraph::clear()](../src/Symfony/Component/DependencyInjection/Compiler/ServiceReferenceGraph.php#L68) uses a [Rust plan](src/dependency_injection/graph_cleanup.rs) to preserve the iteration order of a dense node map. Planning retains duplicate entries and initially empty nodes. A destructor can attach a link to a later node. An override, a lazy node, a referenced list or a hole in the map leaves the original loop in PHP before any write.

The [Zend bridge](src/zend_bridge.c) keeps the map alive while applying the plan. It clears outgoing links before incoming links and checks for exceptions after each assignment. It rechecks property slots when a destructor rebinds a list or resets a later node. Rust holds no borrow during destruction. The current node survives the iteration snapshot even if a recursive clear throws. PHP still assigns the empty map and retains the final loop variable.

A destructor inspecting `debug_backtrace()` sees `symfony_rust_clear_graph` in the native path where PHP shows `ServiceReferenceGraphNode::clear`. The original traversal handles active Zend observers. Disable the helper to inspect the original PHP stack.

[Nine tests](tests/GraphCleanupTest.php) cover snapshots, recursive exceptions, collection, late changes and overrides. Reversing the Rust plan in a private build failed four of them in both preload modes. The 2,247 original DI cases alone did not detect that change. The [JIT comparison](integration/di-graph-cleanup.php) checks the last node directly at the stack buffer boundary of 64 entries. PHP 8.5.6 and debug PHP 8.5.14 agreed on 1,024 generated graphs with retained snapshots and weak references. Fourteen scenarios compared destructor order, state and exceptions.

### Graph cleanup measurements

Run the [cleanup benchmark](benchmarks/di-graph-cleanup.php) with `python3 rust/tools/benchmark-json-controller.py --container-graph-cleanup --iterations 4096 --rounds 31 --extension "$extension"` and repeat with `--preload-compiler`. Each iteration rebuilds the graph outside the timed region. The table shows the range of median time saved for 1, 4, 64 and 256 source nodes on macOS arm64 with OPcache and PHP 8.5.6. The PHP reference is `42c5c3beed` and the previous extension is `f697b7c4f5`.

| Operation | PHP | PHP with compiler preload | Previous extension |
| --- | ---: | ---: | ---: |
| Alias edges | 8.49% to 27.26% | 11.51% to 25.23% | 18.45% to 29.91% |
| Direct references | 21.44% to 27.97% | 15.15% to 25.38% | 18.23% to 28.97% |
| Six references per service | 6.41% to 21.60% | 5.03% to 10.39% | 10.26% to 13.66% |
| Self references | 4.00% to 27.79% | 3.52% to 25.49% | 6.45% to 28.36% |
| Retained node map | 18.65% to 32.01% | 17.30% to 31.91% | 23.54% to 36.56% |
| Retained incoming list | 26.24% to 53.21% | 22.22% to 51.34% | 23.65% to 53.91% |

An earlier implementation inspected every edge before releasing its list. This added 67% to cleanup time for 256 services with six references each in the initial profile. Validating the node map once removed that overhead. The single self reference saved only about five nanoseconds, so its margin is sensitive to measurement noise.

Across both preload modes, [alias analysis](benchmarks/di-graph-aliases.php) saved 45.59% to 98.19% and the three [full compilations](benchmarks/di-reference-analysis.php) saved 29.38% to 74.83% over PHP. Those comparisons include the other native compiler operations.

## Linking service aliases

[AnalyzeServiceReferencesPass](../src/Symfony/Component/DependencyInjection/Compiler/AnalyzeServiceReferencesPass.php#L74) now builds ordinary alias edges before it visits the definitions. The [Rust resolver](src/dependency_injection/aliases.rs) follows a chain once, then records the destination on the way back. The temporary table uses the original bucket offsets, including deleted entries. This keeps the total walk linear in the number of slots, even for a long chain in reverse order. Tables of up to eight slots fit on the stack.

The [writer](src/dependency_injection.rs) visits aliases in insertion order and omits missing targets. Each edge has a null value and all flags clear. PHP retains the original alias, definition, nodes and shared edge. The plan lives only for this call. Later consumers resolve their references against the pass snapshot independently.

The [bridge](src/zend_bridge.c) verifies both snapshots and the graph before writing. A cold graph leaves the first autoload to PHP. For more than eight aliases it can resume after the first connected pair, once the checks confirm the same source and target. If the loader replaced a definition, PHP continues from the next alias. Custom casts, lazy objects and overridden builder methods stay in PHP. The native helper declines cycles before writing. The original pass still requires acyclic inputs.

[Six tests](tests/GraphAliasesTest.php) and a [JIT check](integration/di-graph-aliases.php) cover numeric keys, holes, autoload, exceptions, late replacements and pass reuse. Skipping the first slot in an isolated build failed one original test and three new tests in both preload modes. PHP 8.5.6 and debug PHP 8.5.14 matched all 2,247 original DI cases, 4,974 assertions and ten optional skips. The PHP reference, checkout and extension agreed on 1,024 generated graphs analyzed twice. Six FPM workers handled 12 requests of 128 graphs each.

### Alias graph measurements

Run the [alias benchmark](benchmarks/di-graph-aliases.php) with `python3 rust/tools/benchmark-json-controller.py --container-graph-aliases --rounds 31 --iterations 4096 --extension "$extension"`. Repeat with `--preload-compiler`. The table shows median time saved across 1, 4, 64 and 256 aliases on macOS arm64 with PHP 8.5.6 and OPcache. The PHP reference is `42c5c3beed`. The previous extension is `5043db776d`.

| Operation | PHP | PHP with compiler preload | Previous extension |
| --- | ---: | ---: | ---: |
| Direct aliases | 50.67% to 77.14% | 51.81% to 76.71% | 31.93% to 76.16% |
| Missing services | 50.09% to 87.28% | 45.89% to 87.13% | 5.85% to 86.79% |
| Aliases to earlier entries | 52.40% to 98.00% | 51.32% to 97.91% | 31.53% to 98.18% |
| Aliases to later entries | 55.75% to 98.17% | 52.12% to 97.97% | 31.31% to 97.91% |
| One consumer per alias | 64.69% to 89.70% | 64.12% to 87.74% | 25.43% to 80.00% |
| Numeric aliases | 51.32% to 76.06% | 53.48% to 76.28% | 33.20% to 75.59% |

The [reference benchmark](benchmarks/di-reference-analysis.php) with `--container-reference-analysis` includes three full compilations. The complete extension saved 37.62% to 71.75% against PHP, and 32.04% to 69.21% with compiler preload. These measurements include all earlier compiler changes.

The first analysis of a chain pointing to later entries takes longer than PHP for one and four aliases. For 256 aliases, resuming after autoload reduced the first pass from 2.24 ms on the previous extension to 0.30 ms. The table reports median microseconds over 21 fresh CLI processes per case. The preloaded runs include the compiler, node and edge classes.

| Aliases | PHP | Previous | Current | PHP preloaded | Previous preloaded | Current preloaded |
| ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 1 | 227.96 | 234.08 | 245.62 | 12.00 | 28.79 | 32.79 |
| 4 | 218.54 | 236.17 | 228.83 | 15.75 | 33.83 | 35.04 |
| 64 | 382.17 | 382.75 | 256.00 | 162.96 | 181.12 | 44.46 |
| 256 | 2203.54 | 2237.04 | 301.58 | 2002.25 | 1979.67 | 66.08 |

## Building service reference graphs

[AnalyzeServiceReferencesPass](../src/Symfony/Component/DependencyInjection/Compiler/AnalyzeServiceReferencesPass.php#L159) now connects ordinary definitions directly from the [Rust plan](src/dependency_injection/reference_analysis.rs). Each pass still exposes the original PHP nodes and edges. The read-only `symfony_rust_reference_analysis` operation still returns the ordered rows without changing the graph.

The [writer](src/dependency_injection.rs) checks the entire root before inserting its first node. Every existing endpoint must match its identifier and the exact service definition. A changed value, custom node, lazy object or unusual list leaves that root to PHP. The original traversal handles the first autoload, so the loader can still replace a later definition. Alias resolution uses the pass snapshot. The [initial alias loop](#linking-service-aliases) can also run in Rust. Expressions and application callbacks run in PHP.

Rust keeps the first edge inline and allocates a vector on the second. [Zend](src/zend_bridge.c) checks the original class layouts and owns all objects. Inserting the source before the destinations preserves node order. Both adjacency lists receive the same edge, including self references. Repeated references create separate edges. Copy-on-write keeps previous arrays intact. Neither a map bucket nor a PHP value is retained by Rust across calls.

[Eight tests](tests/GraphConnectionsTest.php) exercise numeric keys, graph growth, snapshots, replacements, exceptions, lazy initialization, subclasses and cycle collection. The [JIT check](integration/di-graph-connections.php) calls the writer directly to distinguish a native result from PHP fallback. Reversing edge insertion in a separate build failed three original tests and one additional test, with and without preload.

PHP 8.5.6 and debug PHP 8.5.14 matched on 2,247 original cases, 4,974 assertions and ten optional skips. Pinned PHP, the checkout and the extension agreed on 1,024 generated containers analyzed twice and 1,024 direct graph sequences of 24 connections. Six persistent PHP-FPM workers each handled 12 requests of 128 generated graphs. A PHP compiler pass read the graph, changed eight controllers and reran the analysis. Generated files and 480 responses per backend matched across three layouts with and without preload.

### Graph construction measurements

Reproduce the [service analysis workload](benchmarks/di-reference-analysis.php) with `python3 rust/tools/benchmark-json-controller.py --container-reference-analysis --rounds 31 --iterations 4096 --extension "$extension"`. Repeat with `--preload-compiler`. The table shows the range of median time saved across sizes, using PHP 8.5.6 with OPcache on macOS arm64. The PHP reference is `42c5c3beed`. The previous extension is `c4527d3a11`.

| Operation | PHP | PHP with compiler preload | Previous extension |
| --- | ---: | ---: | ---: |
| Empty definitions | 64.20% to 72.48% | 65.23% to 73.42% | 6.87% to 7.50% |
| Direct references | 69.20% to 75.15% | 69.19% to 75.66% | 45.42% to 54.65% |
| Alias chains | 60.28% to 75.52% | 60.73% to 76.02% | 33.80% to 53.65% |
| Iterators | 74.35% to 79.24% | 74.78% to 79.64% | 56.50% to 63.72% |
| Calls with a wither | 80.29% to 84.23% | 80.98% to 84.69% | 62.78% to 69.04% |
| Nested definitions | 77.47% to 82.75% | 78.25% to 83.22% | 43.85% to 51.90% |
| Full compilation | 30.88% to 69.66% | 31.32% to 69.46% | 1.35% to 18.99% |

Before the final run, a separate 15-round comparison checked the first allocation using 1,536 iterations. Holding a single edge inline and checking the property defaults during class binding saved 3.91% to 5.91% on direct references compared with the initial graph writer.

The first analysis was also measured across 21 fresh CLI processes per size and backend. The table gives medians in microseconds. Timing starts after the builder, pass and empty graph have been created. The preload variant loads the compiler, node and edge classes before measurement.

| Consumers | PHP | Previous | Current | PHP preloaded | Previous preloaded | Current preloaded |
| ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 1 | 160.67 | 202.88 | 192.75 | 14.12 | 32.75 | 32.08 |
| 8 | 176.67 | 215.50 | 205.38 | 30.04 | 42.75 | 34.79 |
| 64 | 283.75 | 269.92 | 232.17 | 136.62 | 100.79 | 58.96 |
| 512 | 1103.67 | 689.38 | 423.67 | 952.58 | 531.29 | 230.29 |

The current extension reduced first analysis time against the previous one at every measured size. The PHP reference still wins for one and eight consumers in isolation. An eleven-round trace with the same autoload callback found only the node and edge classes loading during the first pass. Preloading removed both loads. With preload and the validity and alias resolution passes run first, the median for eight consumers went from 26.17 µs in PHP to 22.29 µs with the extension. One consumer still took 18.88 µs against 11.17 µs in PHP. The performance gate remains open.

## Inline factory receivers

A private service can become the receiver of a factory during compilation. [PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php#L1531) emits `(new \Shop())->cart()` for a constructor and `[\Store::open(), 'cart']()` for a factory result. The [Rust writer](src/dependency_injection/dynamic_factories.rs) now emits both forms in a single statement. The [adapter](src/dependency_injection.rs) bounds the traversal to 16 nested receivers, reads the current arguments and preserves duplicate reset methods in tag order.

The [Zend bridge](src/zend_bridge.c) distinguishes a missing definition from an entry mapped to null using the original SPL storage. A callback, subclass, lazy object, error, setup call, property or configurator returns control to PHP. Plain [frozen parameters](src/dependency_injection/parameter_dump.rs) can supply scalar or cached string arguments. Dynamic and required parameters, deprecations and custom conversions retain the PHP lookup.

Each new dumper starts with a fresh export cache. [Cold constructors](src/dependency_injection/array_dump.rs) stage positional arguments before the class. A failed outer argument discards the staged entries. PHP binds the original namespace functions before Rust can reuse their results. Successful statements publish the ordered delta after Rust releases its borrows. Direct adapter calls keep the cache unchanged.

[Ten tests](tests/InlineReceiversTest.php) cover invocation syntax, cache order, callbacks, retries, lifetimes, reset methods and compiled services. A separate extension that injected a comment into the receiver expression caused seven failures with and without preload. The original suite accepted that change. [JIT checks](integration/di-inline-receivers.php) exercise native output and cyclic input. [Namespace checks](integration/di-inline-receivers-binding.php) install overrides before and after the first use.

PHP 8.5.6 and debug PHP 8.5.14 matched the reference for 384 receiver combinations and 4,096 generated graphs in 24 runs. Six PHP-FPM workers each served 12 requests of 128 graphs. Local checks compared 2,190 service values across 18 compiled layouts, then 480 responses per backend from eight controllers and the generated PHP files in three layouts with and without preload.

### Inline receiver measurements

Run [the benchmark](benchmarks/di-inline-receivers.php) with `python3 rust/tools/benchmark-json-controller.py --container-inline-receivers --rounds 31 --iterations 4096 --extension "$extension"`. Adding `--preload-compiler` loads the [compiler](preload/di-compiler.php) and [dumper dependencies](preload/di-dumper.php) for both implementations.

Median time saved in 31 alternating rounds on macOS arm64 with PHP 8.5.6 and OPcache. The PHP reference is `42c5c3beed`. The previous extension is `8e0d3fac65`.

| Repeated workload | PHP | PHP with preload | Previous extension without preload |
| --- | ---: | ---: | ---: |
| Frozen scalar parameter | 79.31% to 82.88% | 79.24% to 82.77% | 77.71% to 79.65% |
| Tracked receiver | 76.33% to 79.62% | 76.32% to 79.58% | 70.13% to 71.52% |
| All 20 receiver cases | 53.50% to 84.69% | 53.91% to 84.45% | 2.54% to 79.65% |
| Nine complete dumps | 27.94% to 57.12% | 28.76% to 57.19% | 7.31% to 14.98% |

In the initial implementation each new dumper delegated the first constructor export to PHP. For one factory the single-file dump took 1.06% longer than the previous extension. Staging the exports reduced this case from 17.39 to 15.24 µs in the final comparison.

The first dump was timed separately across 21 fresh CLI processes per size and backend. Medians below are in microseconds, excluding process startup, preload and builder compilation. Positive changes indicate longer times than the corresponding PHP baseline.

| Private factories | PHP | Rust | Change | PHP with preload | Rust with preload | Change |
| ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 1 | 1,259.38 | 1,309.17 | +3.95% | 147.00 | 187.79 | +27.75% |
| 8 | 1,322.54 | 1,362.42 | +3.01% | 229.83 | 233.67 | +1.67% |
| 64 | 1,748.88 | 1,598.96 | -8.57% | 671.83 | 472.25 | -29.71% |

A local autoload trace of the first dump found two Config resources, Variable, LazyServiceDumper and its interface. Preload removed all five loads. The first small dumps still need work. The component performance requirement remains open.

## Expression factory dumps

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php#L1531) normally renders a call argument list before selecting the factory. An expression such as `@=arg(0) + args.count()` uses a service locator instead. [Rust](src/dependency_injection/expression_dump.rs) skips the unused list for plain integers, booleans and nulls once PHP has bound the export and prefix functions. This requires an exact definition and an unmodified factory predicate. The four-argument call to `symfony_rust_instance_statement` keeps its previous results. The dumper opts in with a fifth argument and receives `false` only when it can skip that list.

After factory selection, [the locator writer](src/dependency_injection/locator_dump.rs) reads the current definition again. It stages the service IDs and exported literals until every row is valid and emits two empty arrays for an empty list. PHP publishes the changes and enables the generated service getter before invoking the expression compiler. The original wrapper construction handles first autoload, overridden definitions, observable values and unsupported layouts. PHP retains expression providers, syntax errors and reentrant compilation.

[Six tests](tests/ExpressionDumpsTest.php) cover generated values, typed aliases, sparse keys, changed arguments and retries. [JIT checks](integration/di-expression-dumps.php) verify the native result and the lifetime of references. The [namespace check](integration/di-expression-dumps-binding.php) changes arguments between the two reads. Returning a locator containing 37 instead of 123 made the [original test](../src/Symfony/Component/DependencyInjection/Tests/Dumper/PhpDumperTest.php#L2188) compute 75 instead of 247. All six additional tests rejected the same mutation.

PHP 8.5.6 and debug PHP 8.5.14 matched the pinned implementation across 128 factory cases, 24 provider scenarios, 2,190 service values from 18 compiled containers and 4,096 generated inputs in 24 runs. Six PHP-FPM workers each handled 12 requests of 128 inputs. Eight controller services returned identical responses through HttpKernel across three file layouts with and without preload, including 480 responses per backend and byte-identical generated PHP.

### Expression factory measurements

Run [the benchmark](benchmarks/di-expression-dumps.php) with `python3 rust/tools/benchmark-json-controller.py --container-expression-dumps --rounds 31 --iterations 4096 --extension "$extension"`. For this workload, `--preload-compiler` loads the compiler and [five dumper dependencies](preload/di-dumper.php) after Composer. The runner includes ExpressionLanguage and Cache in the pinned source tree. The complete dumps create a new dumper for each iteration and use 1, 8 or 64 factories.

Median time saved in 31 alternating rounds on macOS arm64, PHP 8.5.6 with OPcache, against pinned PHP at `42c5c3beed` and the extension at `a4a9c099d4`. Percentages below one point are inconclusive.

| Repeated workload | PHP | PHP with preload | Previous extension without preload |
| --- | ---: | ---: | ---: |
| No arguments | 6.49% to 7.18% | 7.66% to 8.28% | 14.17% to 14.61% |
| All 16 factory cases | 6.49% to 94.63% | 7.66% to 94.56% | 9.79% to 41.58% |
| Nine complete dumps | 7.04% to 27.52% | 6.99% to 27.60% | 2.03% to 8.51% |

The first render is a separate cost. An autoload trace during an eight-factory dump found two Config resources, Variable, ServiceLocatorArgument and LazyServiceDumper. Warming the expression parser alone did not remove those loads. Applications that compile containers in long-running processes can include [di-dumper.php](preload/di-dumper.php) after the Composer autoloader and [di-compiler.php](preload/di-compiler.php) in their OPcache preload script. It loads classes without compiling application expressions.

First complete dump in microseconds, medians across 21 fresh CLI processes per size and backend. The timer starts after compiling the definitions and constructing the dumper. It excludes startup and the work moved into preload.

| Factories | PHP | Previous | Rust | PHP preloaded | Previous preloaded | Rust preloaded |
| ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 1 | 1,652.08 | 1,725.96 | 1,682.42 | 256.04 | 276.88 | 276.38 |
| 8 | 1,665.29 | 1,737.25 | 1,773.29 | 326.50 | 325.21 | 319.75 |
| 64 | 2,195.25 | 2,165.29 | 2,160.12 | 889.58 | 768.71 | 731.33 |

Without preload the first dump took 1.84% and 6.49% longer than PHP at one and eight factories. With preload the one-factory dump still took 7.94% longer. The first dump with 64 factories saved 1.60% without preload and 17.79% with it. All 102 existing constructor, function and locator cases had lower medians than pinned PHP in 17 rounds. The component performance gate remains open.

## Container headers

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php#L1726) still supplies the PHP class template, including the namespace, base class, imports and documentation. The [Rust writer](src/dependency_injection/container_header.rs) emits both [metadata constants](#parameter-metadata), the parameter property, the constructor signature and the optional target directory initialization together. The bridge reads the current frozen bag on every call. PHP keeps custom builders and bags, parent constructors, service maps and proxy loading.

Symfony's file layout changes the constructor and the property throughout the generated string. This includes occurrences of `__construct()` and `$parameters = []` inside deprecation messages and parameter names. The native writer preserves these replacements. It declines an unfamiliar template, a second constant placeholder in the prefix, templates larger than 8,192 bytes and expansions over 3 MiB. Each table also keeps the metadata limits.

The first use of a layout or table lets PHP bind the original namespace calls. A first version sorted and exported the rows twice on this path. The binding check now reads the types and line breaks without sorting or allocating rows. It checks all functions reached by a multiline value. Without OPcache, a custom `explode` can install a `str_replace` hook between the two constants. The [binding test](integration/di-container-header-binding.php) failed on the earlier binary and passed after this fix.

[Six tests](tests/ContainerHeaderTest.php) exercise switching layouts, replacing the bag, message collisions, errors and custom getters. The [tracing JIT checks](integration/di-container-header.php) cover native selection, templates, live references and object release. Injecting a bad header into isolated processes caused 22 errors and 73 failures in the original DI suite and failed all six new tests.

PHP 8.5.6 and debug PHP 8.5.14 matched the pinned results across 384 header variants, early and late namespace hooks, 83 boundary cases and 4,096 generated inputs in 20 runs. Six persistent FPM workers each matched 12 requests of 128 inputs. Eight controllers produced identical cache files and 480 matching responses per backend across three layouts with and without preload.

### Container header measurements

Run [the benchmark](benchmarks/di-container-header.php) with `python3 rust/tools/benchmark-json-controller.py --container-header --rounds 31 --iterations 4096 --extension "$extension"`. Repeat with `--preload-compiler`. The header cases vary metadata, message content and file layout. The complete dumps include one public service and 0, 1, 8 or 64 parameters. Timings cover repeated generation with OPcache.

Median time saved on macOS arm64 with PHP 8.5.6 and OPcache against pinned PHP at `42c5c3beed` and the previous extension at `466dbc3d4d`.

| Workload | PHP | PHP with compiler preload | Previous extension without preload |
| --- | ---: | ---: | ---: |
| Class headers | 55.07% to 83.91% | 54.88% to 83.90% | 13.70% to 69.35% |
| Complete dumps | 15.23% to 78.57% | 15.21% to 78.62% | 3.73% to 12.69% |

Another check used 13 new CLI processes per size and backend. The first series initialized the dumper on a different, empty container and then timed the first header for each input. The second measured a complete first dump without that warmup. Both series checked matching PHP source. The first dump took 0.66% to 2.42% longer than PHP with 0 to 8 parameters, then saved 6.58% at 64 and 36.85% at 512. Against the previous extension, the first dump ranged from 0.17% faster to 1.89% slower. Results below are in microseconds.

| Parameters | Header in PHP | Previous extension | Header with Rust | First dump in PHP | Previous extension | First dump with Rust |
| ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 0 | 5.12 | 6.92 | 7.88 | 1,175.92 | 1,190.83 | 1,204.33 |
| 1 | 14.67 | 17.96 | 22.17 | 1,206.12 | 1,224.46 | 1,229.96 |
| 8 | 24.54 | 25.79 | 27.08 | 1,225.00 | 1,235.25 | 1,233.12 |
| 64 | 91.58 | 41.12 | 45.08 | 1,347.54 | 1,256.29 | 1,258.88 |
| 512 | 647.96 | 173.25 | 192.92 | 2,335.75 | 1,447.54 | 1,474.92 |

Representative medians for repeated calls without compiler preload, in nanoseconds.

| Case | PHP | With Rust | Time saved |
| --- | ---: | ---: | ---: |
| No metadata, single file | 2,038 | 915 | 55.07% |
| Multiline messages, split files | 5,058 | 1,299 | 74.31% |
| Message substitutions, target directory | 5,245 | 1,527 | 70.89% |
| 64 parameters, inline factories | 83,796 | 14,325 | 82.90% |
| Empty parameter bag, single file | 17,424 | 10,304 | 40.86% |
| 64 parameters, target directory | 209,613 | 106,098 | 49.38% |

## Parameter metadata

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) asks the active parameter bag for deprecation tuples and required messages. [Rust](src/dependency_injection/parameter_metadata.rs) sorts ordinary names by byte value and writes the rows of `DEPRECATED_PARAMETERS` and `NONEMPTY_PARAMETERS`. Values inside a deprecation tuple retain their original iteration order. The exporter preserves quotes, backslashes, NUL bytes and line breaks. Environment markers remain literal and the export cache stays untouched.

Each method first runs the original PHP sort and emits one row to bind its namespace calls. Rust can then finish the sorted input. Later calls can sort and render the entire table. The first multiline batch also runs through PHP to bind the extra calls in `doExport()`. Numeric keys, sparse outer tables, references and unusual values keep PHP comparison and error handling. The native path accepts at most 4,096 outer slots, 16 slots per tuple, 4,096 bytes per string and 1 MiB of generated rows per native call.

[Six tests](tests/ParameterMetadataTest.php) check ordering, escaping, references, cache isolation and invalid tuples. [Tracing JIT checks](integration/di-parameter-metadata.php) cover the first row, multiline bindings, value changes and object release. Injecting a bad result in isolated processes failed all six new tests and the four original [dumper tests](../src/Symfony/Component/DependencyInjection/Tests/Dumper/PhpDumperTest.php#L588) for the two constants.

PHP 8.5.6 and debug PHP 8.5.14 matched the pinned results on 4,096 generated inputs and 76 boundary cases. Functions defined before and during the run produced identical call traces. Six persistent FPM workers matched 12 requests of 128 inputs each. Eight controllers returned the same 480 responses per backend, with identical generated files across three layouts with and without preload.

### Parameter metadata measurements

Run [the benchmark](benchmarks/di-parameter-metadata.php) with `python3 rust/tools/benchmark-json-controller.py --container-parameter-metadata --rounds 31 --iterations 4096 --extension "$extension"`. Repeat with `--preload-compiler`. The method cases use ordered and reversed names with plain, escaped and binary messages. The full dumps include both constants, one public service and 1, 8 or 64 parameters in one or multiple files. The benchmark checks the repeated output against the first result for each backend.

Median time saved on macOS arm64 with PHP 8.5.6 and OPcache against pinned PHP at `42c5c3beed` and the previous extension at `161d58d9c5`.

| Workload | PHP | PHP with compiler preload | Previous extension without preload |
| --- | ---: | ---: | ---: |
| Deprecation tuples | 65.84% to 90.45% | 65.97% to 90.64% | 65.73% to 90.56% |
| Required messages | 39.91% to 89.99% | 40.05% to 90.19% | 40.29% to 90.08% |
| Complete dumps | 21.69% to 77.39% | 20.99% to 77.33% | 4.00% to 62.87% |

A separate cold check used 13 fresh CLI processes per size and backend. One series initialized an empty dumper before timing both metadata methods. Another timed the entire first dump, including the first use of the dumper. Single-row binding avoids allocating a tail buffer. The two methods together took 1.96 µs longer than PHP for one entry. The smallest complete cold dump took 0.33% longer, while 512 entries saved 38.18%. These are medians in microseconds.

| Parameters | Both methods in PHP | Both methods with Rust | First dump in PHP | First dump with Rust |
| ---: | ---: | ---: | ---: | ---: |
| 1 | 9.17 | 11.12 | 1,352.50 | 1,357.00 |
| 8 | 19.75 | 20.04 | 1,384.00 | 1,349.38 |
| 64 | 89.50 | 35.92 | 1,488.79 | 1,352.79 |
| 512 | 658.08 | 173.75 | 2,525.04 | 1,560.88 |

Representative medians for repeated calls without compiler preload, in nanoseconds.

| Case | PHP | With Rust | Time saved |
| --- | ---: | ---: | ---: |
| One required message | 465 | 276 | 40.63% |
| 8 escaped tuples, reversed | 6,776 | 1,127 | 83.36% |
| 64 binary messages | 39,878 | 3,992 | 89.99% |
| One parameter, split files | 35,731 | 27,981 | 21.69% |
| 64 parameters, single file | 168,896 | 38,188 | 77.39% |

## Static and dynamic parameter defaults

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) builds a static array and a runtime match arm for each deferred value. [Rust](src/dependency_injection/parameter_export.rs) emits the rows directly from the current frozen bag. A nested enum, a generated environment lookup or a target directory expression can defer the whole value. Quoted examples of these calls stay literal. The [environment writer](src/dependency_injection/env_closure_dump.rs) reuses the compiled builder's placeholder map without reading application variables.

Rust stages exports and environment counters until the last row is valid. PHP still resolves parameter names containing environment markers, runs custom builders and handles references, unsupported objects and ambiguous expressions. A rejected batch leaves those operations in their original order, including any earlier error side effects. PHP retains the dynamic flags on the dumper.

A first implementation rendered a complete batch twice while PHP was binding its namespaced functions. PHP now handles the first row of a fresh dump and Rust can emit the rest once those calls have run. An enum skips the regular expression, so that first row cannot bind the lookup check. PHP keeps the final join in this case. The [template filter](src/dependency_injection/parameter_block.rs) removes unused build, deprecation and nonempty checks from the generated methods. Custom functions, changed PCRE limits or a pending PCRE error keep PHP in control.

[Six tests](tests/ParameterDefaultsTest.php) cover ordering, quoted text, repeated placeholders, invalid names, partial failure and live values. The [JIT checks](integration/di-parameter-defaults.php) verify the native outputs, skipped first row, all eight method layouts and object lifetimes. Substituting incorrect defaults in a separate process broke 89 original tests including `testAddParameters` and `testDumpHandlesEnumeration`, and all six new tests.

PHP 8.5.6 and debug PHP 8.5.14 matched 4,096 generated inputs in 20 runs, 56 boundary cases, 1,024 environment and path cases and 288 combinations of method layouts, values and PCRE settings. Each of six persistent FPM workers matched 12 requests of 128 inputs. Across three cache layouts, with and without preload, eight controllers matched the reference files and 480 responses per backend.

### Parameter defaults measurements

Run [the benchmark](benchmarks/di-parameter-defaults.php) with `python3 rust/tools/benchmark-json-controller.py --container-parameter-defaults --rounds 31 --iterations 4096 --extension "$extension"`. Repeat with `--preload-compiler`. Fresh runs clone a dumper with an empty export cache. Warm runs reuse the populated cache. Both measure the complete generated parameter methods. The six full container cases include an enum and nested defaults with single or split files.

A separate first-call check used 13 fresh CLI processes per size and backend. Each process first initialized the dumper on an empty container and then timed the first generation of methods for 1, 8, 64 or 512 nested defaults and an enum. The initial attempt took 30.47% longer than the previous extension on 512 defaults. With first-row handling and the template filter, generation took 21.95% to 51.23% less time than the previous extension and 12.31% to 76.18% less than PHP. The timings exclude application startup.

Median time saved on macOS arm64 with PHP 8.5.6 and OPcache against pinned PHP at `42c5c3beed` and the previous extension at `3fbd892a8a`.

| Workload | PHP | PHP with compiler preload | Previous extension without preload |
| --- | ---: | ---: | ---: |
| 18 fresh method generations | 59.10% to 83.26% | 59.22% to 83.41% | 55.50% to 75.71% |
| 18 cached method generations | 58.69% to 85.47% | 59.24% to 85.55% | 50.68% to 81.93% |
| 6 complete dumps | 26.28% to 76.59% | 28.30% to 76.96% | 11.11% to 51.37% |

| Median without preload | PHP ns | Rust ns | Time saved |
| --- | ---: | ---: | ---: |
| One string, fresh | 8,138 | 3,166 | 61.09% |
| 64 nested defaults, fresh | 151,658 | 30,845 | 79.66% |
| 8 environment defaults, cached | 18,917 | 6,191 | 67.27% |
| 8 enum defaults, fresh | 20,568 | 6,190 | 69.90% |
| 64 mixed defaults, cached | 136,230 | 36,923 | 72.90% |
| One default and an enum, split files | 48,946 | 36,082 | 26.28% |
| 64 defaults and an enum, single file | 244,446 | 57,220 | 76.59% |

## Default parameter exports

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) uses a [Rust exporter](src/dependency_injection/parameter_export.rs) for the arrays in generated default values and the initial dynamic parameter flags. Rust emits explicit numeric keys even for a list. Nested enums use the qualified case name and mark the containing parameter as dynamic. The [default parameter planner](#static-and-dynamic-parameter-defaults) groups whole parameters.

PHP exports a value before its key. For named keys Rust writes the value and all its children first, then moves the key to the start of that row in the output buffer. Exports stay in a temporary array until the whole input is supported. If a later item needs PHP, the original traversal sees the unchanged cache and retains the exact failure path and any preceding enum flag. An enum implementing `ArgumentInterface` is a special argument and still fails.

The native walk accepts 4,096 entries across 32 nested levels, at most 256 spaces of indentation and 1 MiB of output. References, unknown objects, relative path substitutions and unresolved environment placeholders retain PHP handling. The first empty array measurements were slower than PHP. Caching the validated empty source by indentation removed that cost. PHP binds the closing and per-row formatting functions independently.

[Five tests](tests/ParameterExportsTest.php) exercise cache order, nested cases, binary strings, exception paths and generated services. The [JIT checks](integration/di-parameter-exports.php) cover live references, rejected batches and temporary object lifetimes. Substituting a single null row for each nonempty export in an isolated process broke 89 original tests, including `testAddParameters` and `testDumpHandlesEnumeration`, and all five new cases.

Local comparisons on PHP 8.5.6 and debug PHP 8.5.14 matched 4,096 generated inputs in 16 configurations. Separate checks covered 56 boundary cases and 1,024 combinations of environment markers, counters and paths. Each of six persistent FPM workers handled 12 requests of 128 inputs. Across three cache layouts, with and without preload, eight controllers matched the pinned files and all 480 responses per backend.

### Default parameter export measurements

Run the [benchmark](benchmarks/di-parameter-exports.php) with `python3 rust/tools/benchmark-json-controller.py --container-parameter-exports --rounds 31 --iterations 4096 --extension "$extension"`. Repeat with `--preload-compiler`. Fresh exports use an empty cache and warm exports reuse populated entries. The benchmark scales repetitions by input size. Complete dumps use a new dumper for 1, 8 or 64 nested defaults and an enum in single and split files.

Median time saved on macOS arm64 with PHP 8.5.6 and OPcache against pinned PHP at `42c5c3beed` and the previous extension at `7983ec774c`. These measurements cover code generation.

| Workload | PHP | PHP with compiler preload | Previous extension without preload |
| --- | ---: | ---: | ---: |
| 22 fresh exports | 8.11% to 87.64% | 8.13% to 87.59% | 9.52% to 88.06% |
| 22 cached exports | 21.50% to 88.30% | 21.43% to 88.29% | 21.53% to 88.68% |
| 6 complete dumps | 17.85% to 52.17% | 18.41% to 51.89% | 6.69% to 51.81% |

| Median without preload | PHP ns | Rust ns | Time saved |
| --- | ---: | ---: | ---: |
| Empty array, fresh | 273 | 251 | 8.11% |
| 64 numeric keys, fresh | 20,320 | 2,512 | 87.64% |
| 8 nested values, cached | 11,855 | 3,102 | 73.83% |
| 8 enum cases, fresh | 2,480 | 874 | 64.78% |
| 64 dynamic flags, cached | 18,383 | 4,219 | 77.05% |
| One default and an enum, split files | 49,168 | 40,393 | 17.85% |
| 64 defaults and an enum, single file | 244,818 | 117,095 | 52.17% |

## Parameter expressions

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) calls the [Rust parameter renderer](src/dependency_injection/parameter_dump.rs) when compiling a service argument or interpolated string. Rust checks the current frozen bag on each call. Missing and dynamic names generate a runtime `getParameter()` call. A present null value generates `NULL`. Scalars and empty arrays keep their PHP literals.

For a nonempty array the generated service reads the container's parameter slot. PHP normally renders the entire array and discards the expression. Rust visits keys and values in order and stages only the exports that subsequent calls can observe. It commits them after the full traversal succeeds. The walk accepts at most 4,096 entries, 32 nested array levels and 1 MiB of text. If a later value needs PHP, the original traversal starts with the unchanged cache.

Custom bags, deprecations, nonempty constraints, references and callbacks remain in PHP. Differential checks found that PHP 8.5 warns when a scalar NaN is converted to a boolean after export. This case keeps the original check and warning order.

[Six tests](tests/ParameterDumpsTest.php) cover scalar types, quoting, cache isolation, dynamic values in a generated service, custom getters and failure order. The [JIT check](integration/di-parameter-dumps.php) exercises native bindings, deprecations, warning delivery and 1,024 successive bag replacements. Forcing every expression to `NULL` in an isolated process broke nine original tests, including `testArrayParameters`, and the six added cases.

On PHP 8.5.6 and debug PHP 8.5.14, 4,096 generated inputs matched the pinned source, warnings, exceptions and cache entries in 16 configurations. Separate comparisons covered 56 boundary inputs, early and late namespace overrides, and six persistent FPM workers serving 12 requests of 128 inputs each. Eight controllers matched across three cache layouts with and without preload, including generated files and 480 responses per backend.

### Parameter expression measurements

Run the [benchmark](benchmarks/di-parameter-dumps.php) with `python3 rust/tools/benchmark-json-controller.py --container-parameter-dumps --rounds 31 --iterations 4096 --extension "$extension"`. Repeat with `--preload-compiler`. Preparing the dynamic flags populates the export cache, so the benchmark clears that cache before taking fresh clones. The warm cases reuse populated caches. Complete dumps use a fresh dumper for a controller with a label, a region from the environment and 1, 8 or 64 nested entries. Repetitions scale with the input size.

Median time saved on macOS arm64 with PHP 8.5.6 and OPcache against pinned PHP at `42c5c3beed` and the previous extension at `3d389c15d9`. These measurements cover code generation.

| Workload | PHP | PHP with compiler preload | Previous extension without preload |
| --- | ---: | ---: | ---: |
| 20 fresh expressions | 24.85% to 96.90% | 24.16% to 96.88% | 7.38% to 69.90% |
| 20 cached expressions | 43.09% to 97.91% | 42.50% to 97.90% | 42.12% to 77.56% |
| 6 complete dumps | 13.04% to 39.49% | 12.46% to 39.22% | 2.60% to 4.03% |

| Median without preload | PHP ns | Rust ns | Time saved |
| --- | ---: | ---: | ---: |
| Cached string | 387 | 96 | 75.32% |
| Missing name | 233 | 133 | 43.09% |
| Dynamic parameter, fresh | 403 | 303 | 24.85% |
| 64 string keys, fresh | 55,257 | 9,558 | 82.70% |
| 64 nested entries, cached | 83,699 | 4,790 | 94.28% |
| One entry, split files | 53,274 | 46,326 | 13.04% |
| 64 entries, single file | 210,434 | 127,330 | 39.49% |

## Tagged class map and array dumps

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) sends resolved class maps and ordinary argument arrays to the same [Rust renderer](src/dependency_injection/array_dump.rs). The PHP adapter first checks whether the entire array matches a parameter. For nested arrays Rust skips that strict search only when no parameter could match its size. With interpolation off, even a matching array remains a literal.

Zend supplies the current list shape, including holes and reordered numeric keys. Rust emits keys and values in order and reuses pending exports for repeated class names. The cache keeps the original quoted text even when the generated expression collapses doubled percent signs. Standard references use live aliases, local variables and definitions. Custom references, real parameter substitutions, uncertain nested searches and inputs beyond the traversal limits return control to PHP without publishing the partial cache.

An empty map originally took longer than PHP even with the array result cached. Sending the map straight to the shared array method avoids a second trip through the full value dispatcher. The adapter saves the two variable scopes separately and restores both in `finally`. Only a validated native result can populate the empty array cache.

[Six tests](tests/TaggedClassMapDumpsTest.php) cover the compiled map, parameter precedence, key order, raw exports, interpolation and exceptions. The [JIT check](integration/di-class-map-dumps.php) exercises fresh and cached native paths, definition changes, callback fallback and object lifetimes. Returning an empty array for every nonempty string map in an isolated process broke ten original tests, including `testTaggedClassMapArgument`, and four additional cases.

Local comparisons matched generated code, exceptions and cache entries for 4,096 arrays in each of 16 configurations. Another 1,024 inputs combined environment placeholders and local reference variables. Early and late namespace overrides matched across 512 calls each. The checks included PHP 8.5.6, debug PHP 8.5.14, 12 requests per persistent FPM worker and 480 controller responses per backend across three cache layouts with and without preload.

### Class map dump measurements

Run the [benchmark](benchmarks/di-class-map-dumps.php) with `python3 rust/tools/benchmark-json-controller.py --container-class-map-dumps --rounds 31 --iterations 4096 --extension "$extension"`. Repeat with `--preload-compiler`. Fresh measurements clone a prepared dumper and warm measurements reuse its exports. Each round scales the number of repetitions by the input size. Complete dumps use new dumpers for compiled containers with 1, 8 or 64 tagged resources, in single and split files.

Median time saved on macOS arm64 with PHP 8.5.6 and OPcache against pinned PHP at `42c5c3beed` and the previous extension at `24a34b71d6`. These measurements cover code generation.

| Workload | PHP | PHP with compiler preload | Previous extension without preload |
| --- | ---: | ---: | ---: |
| 22 fresh arrays | 12.19% to 86.52% | 16.07% to 86.44% | 23.18% to 85.15% |
| 22 cached arrays | 19.17% to 90.44% | 19.32% to 90.49% | 32.34% to 90.14% |
| 6 complete dumps | 9.33% to 66.46% | 10.14% to 66.76% | 3.04% to 56.96% |

| Median without preload | PHP ns | Rust ns | Time saved |
| --- | ---: | ---: | ---: |
| Empty map, cached | 284 | 230 | 19.17% |
| One named class, fresh | 1,735 | 710 | 59.08% |
| 64 repeated classes, fresh | 59,092 | 8,272 | 86.00% |
| Eight service references, cached | 15,530 | 1,913 | 87.68% |
| Eight nested arrays, cached | 15,587 | 1,841 | 88.19% |
| One resource, split files | 33,841 | 30,685 | 9.33% |
| 64 resources, single file | 99,107 | 33,238 | 66.46% |

## Environment closure dumps

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) uses the [Rust renderer](src/dependency_injection/env_closure_dump.rs) for ordinary `EnvClosureArgument` values. It emits a closure, an invokable with a default or a stringable wrapper. The generated PHP reads the environment on invocation. The renderer only sees the compiled builder's placeholder map.

A repeated marker contributes one use per distinct exported string. A default that repeats the same expression can reuse its pending export. The [Zend bridge](src/zend_bridge.c) publishes exports and counters together after the entire value has been checked. It caches the declared property offsets for this request and reads each argument anew. PHP retains overridden getters, complex defaults, unresolved markers, nonstandard PCRE settings and inputs outside the parser's limits. A new replacement callback can resolve a late `strtolower` override, so Rust rechecks this function even after binding the other call sites.

[Five tests](tests/EnvClosureDumpsTest.php) cover invocation, defaults, quoting, counter order and exceptions. The [JIT check](integration/di-env-closure-dumps.php) verifies native selection, late binding, rollback and object release. Substituting a null expression in an isolated process broke the original `testAutowireClosure` and all five new tests. The runtime example sets a kernel parameter because a parameterless compiled container on the pinned PHP revision accesses an uninitialized parameter bag when a variable is missing.

Across 4,096 generated arguments, PHP and Rust produced matching source, exports and counters in release and debug builds with and without preload. Six PHP-FPM workers each processed 12 requests of 128 arguments. Eight controllers produced identical cache files and 480 matching responses per backend across single files, split files and inline factories, with and without preload.

### Environment closure dump measurements

Run the [benchmark](benchmarks/di-env-closure-dumps.php) with `python3 rust/tools/benchmark-json-controller.py --container-env-closure-dumps --rounds 31 --iterations 4096 --extension "$extension"`. Repeat with `--preload-compiler`. Each fresh measurement clones the prepared dumper. Each warm measurement reuses a cached export. The six complete dumps use new dumpers for compiled containers with 1, 8 or 64 properties, in single and split files.

Median time saved on macOS arm64 with PHP 8.5.6 and OPcache, compared with pinned PHP at `42c5c3beed` and with the preceding extension at `088484e186`. These measurements cover code generation only.

| Workload | PHP | PHP with compiler preload | Previous extension without preload |
| --- | ---: | ---: | ---: |
| 18 fresh expressions | 61.62% to 66.63% | 61.07% to 66.68% | 61.80% to 67.14% |
| 18 cached expressions | 27.67% to 43.45% | 27.94% to 43.60% | 32.16% to 46.40% |
| 6 complete dumps | 12.96% to 62.86% | 13.27% to 62.70% | 5.56% to 62.76% |

| Median without preload | PHP ns | Rust ns | Time saved |
| --- | ---: | ---: | ---: |
| Direct lookup, fresh | 2,037 | 704 | 65.45% |
| Direct lookup, cached | 487 | 277 | 43.04% |
| Stringable pair, fresh | 2,792 | 931 | 66.63% |
| Stringable pair, cached | 429 | 307 | 28.47% |
| One property, single file | 20,804 | 16,133 | 22.45% |
| 64 properties, split files | 311,018 | 124,798 | 59.87% |

## Service closure dumps

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) reads the wrapped value of each service closure once. The [Rust renderer](src/dependency_injection/closure_dump.rs) emits the deferred expression, the PHP closure attribute and the return type. The body follows aliases. The attribute keeps the ID on the reference received by the dumper and only adds a different class when that ID has a definition. A compiler pass may already have replaced a typed reference to an alias with an ordinary reference to the target.

Rust renders the body first so that class exports enter the cache before the attribute's name. It then moves the prefix in front of the body. The type renderer preserves unions, intersections and the nullable prefix. Optional references also get a nullable return type. An overridden getter, an interpolation or a new method reservation returns control to PHP with the cache intact. PHP owns every runtime closure and constructs the service when the application invokes it.

Closures, iterators and service locators now share the long literal check. At 38 bytes or more **after quoting**, the renderer checks for the case-insensitive environment marker and preserves the original namespace binding of `stripos`. PHP handles possible environment substitutions and records their use. A local comparison of 900 cases matched PHP across all three argument types, including quotes, backslashes and early or late namespace overrides.

[Eight tests](tests/ServiceClosureDumpsTest.php) cover lazy construction, reflection, aliases, current definitions, return types, cache order and exceptions. The [integration check](integration/di-closure-dumps.php) verifies native selection, callbacks and object lifetimes under the tracing JIT. Replacing the result with a null expression failed seven original tests and all eight new tests in both preload modes. A local comparison of 4,096 generated inputs matched output, exceptions and cache effects. Six persistent FPM workers each served 12 requests of 128 inputs. The controller check matched 480 responses per backend and all generated PHP files across three layouts and both preload modes.

### Service closure dump measurements

Run the [benchmark](benchmarks/di-closure-dumps.php) with `python3 rust/tools/benchmark-json-controller.py --container-closure-dumps --rounds 31 --iterations 4096 --extension "$extension"`. Repeat with `--preload-compiler`. Each fresh case uses a clone of the prepared dumper with an empty export cache. Each complete dump uses a new dumper for a compiled builder. Measurements cover generation of PHP source. The application benchmark measures startup and request handling separately.

On macOS arm64 with PHP 8.5.6 and OPcache, all 42 median times improved against PHP at `42c5c3beed` with and without compiler preload. The six complete dumps also took 5.88% to 17.28% less time than the preceding extension at `f807741fa5` without preload.

| Time saved against PHP | Without preload | With compiler preload |
| --- | ---: | ---: |
| 18 fresh closures | 61.03% to 73.39% | 61.10% to 73.25% |
| 18 warm closures | 67.56% to 80.56% | 67.59% to 80.58% |
| 6 complete container dumps | 28.46% to 49.77% | 28.50% to 50.18% |

| Median without preload | PHP ns | Rust ns | Time saved |
| --- | ---: | ---: | ---: |
| Typed closure, shared fresh | 3,543 | 980 | 72.33% |
| Typed closure, shared warm | 2,878 | 587 | 79.62% |
| Typed closure, prototype fresh | 3,468 | 934 | 73.08% |
| Typed closure, prototype warm | 2,791 | 546 | 80.42% |
| Typed closure, alias fresh | 3,093 | 937 | 69.70% |
| Typed closure, alias warm | 2,500 | 574 | 77.03% |
| Container, 1 in one file | 34,090 | 22,170 | 34.97% |
| Container, 1 in separate files | 52,154 | 37,310 | 28.46% |
| Container, 8 in one file | 127,611 | 65,813 | 48.43% |
| Container, 8 in separate files | 153,301 | 86,337 | 43.68% |
| Container, 64 in one file | 854,807 | 429,396 | 49.77% |
| Container, 64 in separate files | 942,080 | 497,842 | 47.16% |

## Rewindable service iterators

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) reads the values of an iterator argument once. The [Rust renderer](src/dependency_injection/iterator_dump.rs) emits the PHP generator in array order for ordinary arguments and resolved tagged iterators. A fixed count needs no closure. When a row depends on service availability or initialization, the count closure reuses the guard from its yield. Symfony's [RewindableGenerator](../src/Symfony/Component/DependencyInjection/Argument/RewindableGenerator.php) still caches the first count. Traversal evaluates the guards each time and preserves shared and non-shared service lifetimes.

The renderer stages new key, literal and class exports in a private array. It only publishes the array once the entire iterator is valid. A custom reference, a parameter needing interpolation, a new factory method reservation or an unsupported expression leaves the whole iterator to PHP. Namespace functions bind at their original PHP call sites. Empty iterators keep the existing empty generator. Native input is limited to 4,096 rows with a 1 MiB output budget.

[Eight tests](tests/IteratorDumpsTest.php) cover repeated traversal, service identity, conditional counts, cache state and exceptions. The [integration check](integration/di-deferred-dumps.php) exercises the renderer with the tracing JIT and checks that references are released. Substituting a null expression broke 13 original cases and seven supplemental cases with and without preload. Local comparisons with PHP at `42c5c3beed` matched the output, cache state and exceptions of 4,096 generated iterators. Six persistent PHP-FPM workers each handled 12 requests with 128 iterators. The eight-controller check matched 480 responses per backend and all generated PHP files across three layouts and both preload modes.

### Iterator dump measurements

Run the [benchmark](benchmarks/di-deferred-dumps.php) with `python3 rust/tools/benchmark-json-controller.py --container-iterator-dumps --rounds 31 --iterations 4096 --extension "$extension"`. Add `--preload-compiler` for the second series. Fresh iterators use a clone of a prepared dumper with an empty export cache. Complete dumps start with a compiled builder and a new dumper per iteration. These times cover code generation. Application boot and request handling are measured separately.

On macOS arm64 with PHP 8.5.6 and OPcache, all 42 median times improved against PHP at `42c5c3beed` in both modes. The six full container dumps also took 5.90% to 24.17% less time than the extension at `343bfda6fa` without preload.

| Time saved against PHP | Without preload | With compiler preload |
| --- | ---: | ---: |
| 18 fresh iterators | 61.80% to 88.81% | 62.96% to 89.22% |
| 18 warm iterators | 69.83% to 91.29% | 71.28% to 91.75% |
| 6 complete container dumps | 29.62% to 56.78% | 29.21% to 57.28% |

| Median without preload | PHP ns | Rust ns | Time saved |
| --- | ---: | ---: | ---: |
| Typed iterator, 1 fresh | 3,217 | 900 | 72.02% |
| Typed iterator, 1 warm | 2,568 | 535 | 79.17% |
| Typed iterator, 8 fresh | 21,272 | 3,361 | 84.20% |
| Typed iterator, 8 warm | 18,950 | 2,119 | 88.82% |
| Typed iterator, 64 fresh | 165,909 | 23,154 | 86.04% |
| Typed iterator, 64 warm | 150,322 | 14,827 | 90.14% |
| Container, 1 in one file | 32,388 | 20,707 | 36.07% |
| Container, 1 in separate files | 50,062 | 35,236 | 29.62% |
| Container, 8 in one file | 115,011 | 55,316 | 51.90% |
| Container, 8 in separate files | 140,913 | 75,242 | 46.60% |
| Container, 64 in one file | 760,461 | 328,690 | 56.78% |
| Container, 64 in separate files | 839,467 | 392,708 | 53.22% |

## Service locator dumps

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) uses the [Rust renderer](src/dependency_injection/locator_dump.rs) for ordinary service locator arguments, including the argument map generated for an expression factory. It walks the PHP array in iteration order, follows aliases and emits both the service and type maps. Resolved lazy proxies use their target. The service row keeps the shared slot, final ID, previously reserved factory method and file loading flag. An uninitialized reference has a null method. Hot services stay in the main file unless deprecated.

The renderer stages new exports and located IDs until the entire argument is known to be safe to render. It can reuse the dumper's existing exports or quote strings using the [shared literal check](#service-closure-dumps). PHP binds namespace functions at the original call sites. It handles new method reservations, error closures, custom getters, interpolated parameters, relative paths that need rewriting and potential environment substitutions. A fallback starts at the first row with the original state, so exceptions still expose exactly the preceding writes. PHP restores the surrounding variable scope in its existing `finally` block.

[Ten tests](tests/LocatorDumpsTest.php) cover the generated bytes and cache state. The [integration check](integration/di-locator-dumps.php) exercises the native operation, late fallback and reference lifetimes with the tracing JIT. Substituting a null expression failed nine original tests and all ten new tests in both preload modes. A local comparison of 4,096 generated maps matched the pinned output, exceptions, cache changes and method reservations. Six persistent PHP-FPM workers each matched 12 requests of 128 maps. Eight controller services produced identical PHP files and 480 matching responses per backend over ten resets, three layouts and two preload modes.

### Service locator dump measurements

See the [ordinary](PERFORMANCE.md#container-locator-dumps) and [preloaded](PERFORMANCE.md#container-locator-dumps-preload) results for the [shared Rust map builder](#building-locator-maps-in-rust).

#### Earlier locator dump measurements

Run the [benchmark](benchmarks/di-locator-dumps.php) with `python3 rust/tools/benchmark-json-controller.py --container-locator-dumps --rounds 31 --iterations 4096 --extension "$extension"`. Add `--preload-compiler` to preload compiler classes. Each fresh map uses a clone of a prepared dumper with empty export and ID caches. The complete container cases construct a new dumper for each iteration on an already compiled builder.

On macOS arm64 with PHP 8.5.6 and OPcache, the 18 fresh maps took 41.02% to 87.35% less time than PHP at `42c5c3beed`. The 18 warm maps took 51.63% to 90.87% less time. All 36 improved with compiler preload as well. The six complete dumps took 27.81% to 50.97% less time without preload and 27.73% to 51.15% less with preload. Against the preceding extension at `65e7fc40a6`, complete dumps took 4.23% to 18.66% less time without preload.

| Median without preload | PHP ns | Rust ns | Time saved |
| --- | ---: | ---: | ---: |
| Typed map, 1 fresh | 2,267 | 914 | 59.67% |
| Typed map, 1 warm | 1,409 | 460 | 67.35% |
| Typed map, 8 fresh | 13,747 | 3,002 | 78.16% |
| Typed map, 8 warm | 9,531 | 1,482 | 84.45% |
| Typed map, 64 fresh | 104,699 | 20,802 | 80.13% |
| Typed map, 64 warm | 75,597 | 10,078 | 86.67% |
| Container, 1 in one file | 36,527 | 24,637 | 32.55% |
| Container, 1 in separate files | 54,965 | 39,679 | 27.81% |
| Container, 8 in one file | 116,379 | 62,066 | 46.67% |
| Container, 8 in separate files | 141,592 | 82,145 | 41.98% |
| Container, 64 in one file | 729,188 | 357,545 | 50.97% |
| Container, 64 in separate files | 809,384 | 414,607 | 48.77% |

## Expression factory arguments

When a factory starts with `@=`, [ContainerBuilder](../src/Symfony/Component/DependencyInjection/ContainerBuilder.php) wraps all arguments in one `ServiceLocatorArgument`. The ordinary parameter bag sees an integer key and an object. It never interpolates the strings inside the wrapper. [Rust](src/dependency_injection/expression_arguments.rs) recognizes this shape and prepares the argument and type maps in one [locator walk](src/dependency_injection/runtime_locators.rs). PHP still creates the wrapper, calls the expression language at the original point in service creation and runs the application's providers. An expression can request one value repeatedly, inspect types, or return the locator itself.

The operation supports the default, plain and frozen parameter bags. The frozen bag also shares the check for literal constructor arguments. A custom bag can replace the wrapper during resolution or unescaping, so it keeps both PHP calls. A typed reference with a custom getter can change a later entry or throw. The PHP walk handles those cases before any getter runs. Definitions, parameters, nested locators, closures and nested expressions remain deferred.

[Ten tests](tests/ExpressionFactoriesTest.php) cover user providers, unused arguments, references, errors and retries. The [integration check](integration/di-expression-factories.php) exercises 4,096 maps, 4,096 callback sequences and 4,096 reference lifetimes. Returning empty maps failed Symfony's original expression factory test and nine of the new tests. Local comparisons also covered 72 PHP-FPM requests across six workers and 72 expression factories in eight compiled builders and their PHP dumps.

### Expression factory measurements

See the [ordinary](PERFORMANCE.md#container-expression-factories) and [preloaded](PERFORMANCE.md#container-expression-factories-preload) results for the [shared Rust map builder](#building-locator-maps-in-rust).

#### Earlier expression argument measurements

Run the [benchmark](benchmarks/di-expression-factories.php) with `python3 rust/tools/benchmark-json-controller.py --container-expression-factories --rounds 31 --iterations 2048`, then repeat with `--preload-compiler`. Each iteration fetches an unshared consumer whose property comes from an unshared expression factory. Initial parsing and setup happen before measurement.

On macOS arm64 with PHP 8.5.6 and OPcache, the 24 median times fell by 8.51% to 22.15% against PHP at `42c5c3beed` and by 6.46% to 20.90% with compiler preload. A short first run lost time on one service lookup with the frozen bag. Sharing the argument check with the frozen bag removed that cost. In a separate comparison with the extension at `3fad9fd903`, the same cases took 4.22% to 12.90% less time. The existing benchmarks for callable factories and locators also stayed ahead of pinned PHP with and without preload.

| Expression workload | Default PHP ns | Default Rust ns | Frozen PHP ns | Frozen Rust ns |
| --- | ---: | ---: | ---: | ---: |
| Empty | 3,854 | 3,463 | 3,858 | 3,451 |
| Scalar | 4,284 | 3,838 | 4,285 | 3,850 |
| Named | 4,656 | 4,228 | 4,641 | 4,210 |
| Typed | 4,575 | 4,142 | 4,574 | 4,127 |
| Unused | 4,316 | 3,873 | 4,334 | 3,880 |
| Service | 4,467 | 4,037 | 4,475 | 4,060 |
| Count | 5,048 | 4,336 | 5,041 | 4,325 |
| Many | 7,536 | 5,867 | 7,506 | 5,882 |
| Parameter | 4,236 | 3,788 | 4,185 | 3,737 |
| Placeholder | 4,295 | 3,816 | 4,279 | 3,833 |
| Nested | 4,470 | 4,090 | 4,437 | 4,047 |
| Sparse | 4,762 | 4,306 | 4,751 | 4,293 |

## Runtime service locators

[ContainerBuilder](../src/Symfony/Component/DependencyInjection/ContainerBuilder.php) reads a `ServiceLocatorArgument` once. [Rust](src/dependency_injection/runtime_locators.rs) walks its entries in order and prepares the deferred argument rows and provided types together. Each row uses PHP array assignment rules for its key and keeps the two arguments `[$value, null]`. Calling the locator still goes through the builder's own resolver. Replacing a service, looking up an optional dependency and creating an unshared service all take effect at lookup time.

An ordinary `TypedReference` supplies the declared type. Untyped entries use `?`. A foreach by value copies the current value of a reference and preserves references nested inside it. Zend owns all copies. A lazy reference, subclass, missing property or other object discards the partial maps and resumes the PHP walk before any getter has been called. A custom getter can throw or change a later reference.

[Ten tests](tests/RuntimeLocatorsTest.php) exercise both implementations. The [integration check](integration/di-runtime-locators.php) compares 4,096 maps, changes a live service 4,096 times and checks that 4,096 captured references are released. At `3fad9fd903`, forcing empty maps failed all ten supplemental tests and Symfony's expression factory test. The expression factory now prepares its maps separately. Local comparisons also covered 12 requests on each of six PHP-FPM workers. In a separate comparison with eight controller containers, Symfony's compiled builder exposed `?` for the transformed locator entries and the dumped PHP exposed the service class. Both backends matched the respective reference and returned the same shared instances.

### Runtime locator measurements

See the [ordinary](PERFORMANCE.md#container-runtime-locators) and [preloaded](PERFORMANCE.md#container-runtime-locators-preload) results for the [shared Rust map builder](#building-locator-maps-in-rust).

#### Earlier runtime locator measurements

Run the [benchmark](benchmarks/di-runtime-locators.php) with `python3 rust/tools/benchmark-json-controller.py --container-runtime-locators --rounds 31 --iterations 16384` and again with `--preload-compiler`. The loop creates at least 32 locators per sample, using the iteration budget divided by the number of entries. It checks the types, count and last lookup outside the timed loop.

On macOS arm64 with PHP 8.5.6 and OPcache, median construction times fell by 2.38% to 54.35% compared with PHP at `42c5c3beed`. With compiler preload they fell by 3.63% to 54.33%. In a separate run against the extension at `9ce46901d2`, the same 24 workloads took 3.93% to 53.99% less time. The first prototype lost time on some one-entry maps. Checking for the argument before the other wrapper classes and building a packed result reduced that cost. The smallest difference was about nine nanoseconds.

| Map without preload | Entries | PHP ns per locator | Rust ns per locator |
| --- | ---: | ---: | ---: |
| Named | 1 | 378 | 351 |
| Named | 256 | 16,379 | 8,638 |
| Numeric | 1 | 363 | 338 |
| Numeric | 256 | 12,932 | 7,097 |
| Typed | 1 | 391 | 353 |
| Typed | 256 | 19,337 | 8,827 |
| Mixed | 1 | 390 | 353 |
| Mixed | 256 | 17,514 | 8,761 |
| Sparse | 1 | 368 | 359 |
| Sparse | 256 | 13,051 | 8,132 |
| Literal | 1 | 371 | 348 |
| Literal | 256 | 13,574 | 7,233 |

## Factory and configurator targets

[ContainerBuilder](../src/Symfony/Component/DependencyInjection/ContainerBuilder.php) resolves the target of a factory before resolving constructor arguments. It looks up the configurator after property writes and method calls. A factory can change a parameter or replace a service between these two lookups.

[Rust](src/dependency_injection/runtime_receivers.rs) checks the current inline, private and shared maps for an ordinary reference. A request for an already initialized service stops there. Other lookups may use a plain definition or follow a non-deprecated builder alias. Each step first checks the parent container's aliases, factories, method and file maps, the loading guard and the special container ID. A chain requiring more than eight lookups returns to PHP.

The native result is a callable pair for an available target, a service ID for an existing declaration, true for an inline definition or null when the original PHP resolution is required. The private `doGet()` method accepts the selected definition and still checks errors, marks loading and clears that marker on exit. PHP takes the method name from the definition and the resolved receiver from the pair. It owns object creation and invocation, argument unpacking, deprecation notices and eviction on failed configuration. An inline definition can supply both targets in one creation. A subsequent retrieval of a non-shared service starts with a fresh inline map.

The bridge accepts a standard parameter bag and a two-element list with a string method. Class names and whole parameters use the original function bindings. Dynamic expressions, escaped values, environment variables, custom bags and references to array elements stay on the PHP path. In particular, assigning the first element of a configurator can change another PHP variable. A factory builds a new pair instead.

[Literal argument classification](src/dependency_injection/runtime_withers.rs) is shared with setters. A fresh positional list or a dense map of ordinary string keys can skip parameter and service resolution if all values are literal. The caller still normalizes constructor keys. References, nested arrays, placeholders, potentially numeric string keys and moved cursors keep PHP behavior.

[Twelve tests](tests/RuntimeReceiversTest.php) check inline reuse, replacement, aliases, failures, custom methods, a cycle and recovery. [Isolated checks](integration/di-receiver-binding.php) exercise early and late namespace declarations. [Another process](integration/di-runtime-receivers.php) checks 4,096 receiver lifetimes. Returning an empty pair produced 17 upstream errors. Always skipping argument resolution produced 75 errors and 16 failures. Both controls used the original suite with and without preload.

The complete DependencyInjection suite matched 2,247 tests, 4,974 assertions and ten optional skips on PHP 8.5.6 and debug PHP 8.5.14. Twenty runs compared 4,096 generated definitions, including runs with each new operation disabled separately. Six PHP-FPM workers each served twelve requests of 128 definitions. Eight builders and their dumped containers agreed on 72 configured services.

### Factory and configurator measurements

Run the [benchmark](benchmarks/di-runtime-receivers.php) with `python3 rust/tools/benchmark-json-controller.py --container-runtime-receivers --rounds 31 --iterations 4096` and repeat with `--preload-compiler`. Times are median microseconds for a warm retrieval of a non-shared service on macOS arm64 with PHP 8.5.6 and OPcache. The PHP reference is `42c5c3beed`. The last column compares separate alternating runs against native revision `1f438b0b39` without preload.

Each operation uses a static class, a parameter, a reference, a typed reference, one alias, two aliases, an inline definition or a non-shared named service. The initial implementation repeated the lookup on a miss. Passing the selected declaration to PHP and skipping redundant argument traversals removed the measured overhead for non-shared services and inline configurators.

| Target | PHP µs | Extension µs | Saved | Preloaded PHP µs | Preloaded extension µs | Saved with preload | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| factory static | 1.760 | 1.177 | 33.09% | 1.756 | 1.187 | 32.42% | 24.41% |
| factory parameter | 2.089 | 1.206 | 42.25% | 2.071 | 1.224 | 40.88% | 34.38% |
| factory reference | 1.881 | 1.155 | 38.60% | 1.870 | 1.167 | 37.59% | 31.08% |
| factory typed | 1.871 | 1.154 | 38.30% | 1.865 | 1.161 | 37.73% | 31.14% |
| factory alias | 2.247 | 1.177 | 47.62% | 2.228 | 1.181 | 47.00% | 41.19% |
| factory chain | 2.570 | 1.191 | 53.64% | 2.539 | 1.195 | 52.92% | 47.66% |
| factory inline | 2.659 | 2.036 | 23.44% | 2.651 | 2.032 | 23.35% | 19.97% |
| factory unshared | 3.045 | 2.131 | 30.01% | 3.006 | 2.120 | 29.46% | 24.84% |
| configurator static | 1.796 | 1.310 | 27.08% | 1.790 | 1.324 | 26.02% | 18.03% |
| configurator parameter | 2.150 | 1.344 | 37.46% | 2.148 | 1.354 | 36.96% | 28.89% |
| configurator reference | 1.930 | 1.314 | 31.88% | 1.918 | 1.325 | 30.94% | 24.00% |
| configurator typed | 1.926 | 1.313 | 31.82% | 1.922 | 1.327 | 30.96% | 23.71% |
| configurator alias | 2.282 | 1.339 | 41.32% | 2.261 | 1.354 | 40.13% | 34.45% |
| configurator chain | 2.611 | 1.349 | 48.34% | 2.585 | 1.372 | 46.93% | 41.78% |
| configurator inline | 2.690 | 2.192 | 18.51% | 2.694 | 2.198 | 18.41% | 14.76% |
| configurator unshared | 3.074 | 2.239 | 27.17% | 3.047 | 2.247 | 26.26% | 22.02% |
| both static | 1.947 | 1.344 | 30.99% | 1.944 | 1.360 | 30.01% | 22.67% |
| both parameter | 2.573 | 1.411 | 45.17% | 2.579 | 1.425 | 44.76% | 39.23% |
| both reference | 2.219 | 1.326 | 40.26% | 2.209 | 1.337 | 39.49% | 34.07% |
| both typed | 2.221 | 1.324 | 40.37% | 2.210 | 1.336 | 39.53% | 33.76% |
| both alias | 2.909 | 1.364 | 53.11% | 2.876 | 1.371 | 52.34% | 47.57% |
| both chain | 3.576 | 1.395 | 60.98% | 3.526 | 1.407 | 60.09% | 56.03% |
| both inline | 2.989 | 2.376 | 20.50% | 2.983 | 2.379 | 20.24% | 17.90% |
| both unshared | 3.326 | 2.316 | 30.37% | 3.292 | 2.315 | 29.67% | 27.20% |

The extra check initially increased the time for small named lists by up to 2.3%. Rechecking the 24 [named argument cases](#constructor-key-measurements) after handling ordinary string keys directly reduced their medians by 20.37% to 86.12% relative to the previous extension.

## Constructor argument keys

[ContainerBuilder](../src/Symfony/Component/DependencyInjection/ContainerBuilder.php) resolves the factory, parameters and service references before normalizing argument names. Even a value that a duplicate name will replace can trigger a lookup or an exception. Positional lists bypass normalization. Calls to constructors, lazy proxies and factories still use PHP argument unpacking and reflection.

For a non-list, [Rust](src/dependency_injection/constructor_keys.rs) removes the prefix through the last dollar sign in each ordinary key. The [shared iterator](src/values.rs) visits integer and string keys in insertion order and skips deleted entries. Zend converts numeric suffixes and copies values, including references, into one new table. A later key can replace an earlier value without changing its position. The source roots all values until the scan finishes.

The first PHP call binds the array functions. A new static closure can resolve a local `preg_replace` declared later under OPcache. The bridge checks the function table again when it grows. Subclasses, execution observers, custom limits, a pending PCRE error, keys over 512 KiB and a CR or LF before the last dollar keep the PHP expression. A fallback discards the partial table before running PHP.

[Six tests](tests/ConstructorKeysTest.php) cover defaults, duplicate names, binary keys, factory order, failed lookups and retries. Returning an empty array in place of the helper failed both original named-argument tests and five new cases with and without preload. [Isolated processes](integration/di-constructor-binding.php) compare early and late namespace declarations. [Reference and lifetime checks](integration/di-constructor-keys.php) exercise PCRE state, holes and 4,096 patterns of overwritten arguments.

On macOS arm64, PHP 8.5.6 and debug PHP 8.5.14 matched the same 2,247 DependencyInjection cases and 4,974 assertions with ten optional skips. Sixteen runs compared 4,096 generated definitions with the pinned source, the checkout, the extension and the extension with this operation disabled. Six PHP-FPM workers each handled twelve requests of 128 definitions. Eight dumped containers and their builders produced matching results for 72 services.

### Constructor key measurements

Run the [benchmark](benchmarks/di-constructor-keys.php) with `python3 rust/tools/benchmark-json-controller.py --container-constructor-keys --rounds 31 --iterations 4096` and repeat with `--preload-compiler`. The table gives median microseconds for a warm `ContainerBuilder::get()` creating a non-shared service on PHP 8.5.6 with OPcache. The PHP baseline is `42c5c3beed`. The last column uses a separate alternating comparison against the native build at `b84aec9bb6` without preload.

The workloads use plain names, dollar prefixes, type prefixes, duplicate names in pairs, numeric suffixes and a static factory. Each result is checked outside the timed loop. The measurements cover complete service creation after the first lookup. They do not measure a cold container or an application request.

| Arguments | PHP µs | Extension µs | Saved | Preloaded PHP µs | Preloaded extension µs | Saved with preload | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| plain 1 | 1.882 | 1.544 | 17.96% | 1.861 | 1.548 | 16.84% | 7.85% |
| plain 8 | 4.137 | 2.742 | 33.72% | 4.116 | 2.741 | 33.40% | 15.46% |
| plain 64 | 22.233 | 12.732 | 42.73% | 22.094 | 12.699 | 42.52% | 19.65% |
| plain 256 | 83.635 | 46.518 | 44.38% | 83.375 | 46.315 | 44.45% | 20.67% |
| named 1 | 1.911 | 1.542 | 19.33% | 1.892 | 1.546 | 18.28% | 9.89% |
| named 8 | 4.414 | 2.820 | 36.12% | 4.373 | 2.820 | 35.50% | 19.25% |
| named 64 | 24.510 | 13.406 | 45.30% | 24.303 | 13.382 | 44.94% | 25.42% |
| named 256 | 93.938 | 49.276 | 47.54% | 92.141 | 48.781 | 47.06% | 27.58% |
| typed 1 | 1.903 | 1.548 | 18.63% | 1.885 | 1.541 | 18.24% | 10.21% |
| typed 8 | 4.437 | 2.816 | 36.53% | 4.392 | 2.823 | 35.71% | 20.04% |
| typed 64 | 24.663 | 13.508 | 45.23% | 24.499 | 13.409 | 45.27% | 26.12% |
| typed 256 | 93.570 | 49.615 | 46.98% | 92.354 | 49.023 | 46.92% | 27.70% |
| duplicates 1 | 1.907 | 1.550 | 18.73% | 1.887 | 1.544 | 18.18% | 9.93% |
| duplicates 8 | 4.433 | 2.759 | 37.76% | 4.362 | 2.759 | 36.76% | 21.28% |
| duplicates 64 | 24.513 | 12.876 | 47.47% | 24.320 | 12.857 | 47.13% | 28.31% |
| duplicates 256 | 94.156 | 48.057 | 48.96% | 93.003 | 47.737 | 48.67% | 28.69% |
| numeric 1 | 1.891 | 1.523 | 19.49% | 1.875 | 1.525 | 18.66% | 9.52% |
| numeric 8 | 4.299 | 2.695 | 37.30% | 4.260 | 2.682 | 37.06% | 21.11% |
| numeric 64 | 23.291 | 12.259 | 47.37% | 23.218 | 12.142 | 47.70% | 27.79% |
| numeric 256 | 87.961 | 44.146 | 49.81% | 87.188 | 43.924 | 49.62% | 29.74% |
| factory 1 | 2.097 | 1.726 | 17.73% | 2.080 | 1.726 | 17.03% | 9.44% |
| factory 8 | 4.738 | 3.167 | 33.16% | 4.722 | 3.167 | 32.93% | 17.57% |
| factory 64 | 26.002 | 14.930 | 42.58% | 25.810 | 14.867 | 42.40% | 23.48% |
| factory 256 | 99.206 | 55.081 | 44.48% | 97.852 | 54.500 | 44.30% | 25.50% |

## Service publication after method calls

A method marked as returning a clone can replace the current service. [ContainerBuilder](../src/Symfony/Component/DependencyInjection/ContainerBuilder.php) shares the service before property injection when no method replaces it. Otherwise it shares the current instance after reaching the last replacement key, even if a missing optional dependency made the method itself a no-op. A later exception still evicts the partial instance. The [Rust scan](src/dependency_injection/runtime_withers.rs) also supplies the existing instance sharing decision for [PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php).

The scan reads every flag in order, preserving sparse, negative and string keys. It keeps the final row alive in the PHP loop variable across property assignment. The builder reads the method list again when execution begins, so overrides and callbacks can still replace it. Rows that could run PHP during inspection use the original loop. If an offset read throws, a `finally` block releases the array before the service while retaining the current row.

For a plain builder and parameter bag, Rust classifies each method's current arguments. A flat list of literal scalars or nulls can go directly to the method. Placeholders and ordinary references still need resolution but can skip both conditional scans. Optional references, nested structures, references to PHP variables, named arguments and custom implementations keep the complete PHP path. The adapter waits for PHP to bind each relevant namespace call before skipping it. [Isolated checks](integration/di-runtime-setter-binding.php) cover early and late function declarations and an override restricted to the parameter bag.

[Ten additional tests](tests/RuntimeWithersTest.php) exercise identity, custom getters, release order, conditional methods, retries and by-reference arguments. The [integration test](integration/di-runtime-withers.php) checks all 4,096 combinations of twelve setters and replacements. A separate comparison matched 4,096 generated definitions in 20 configurations across PHP builds, preload states and backend choices, including each operation disabled separately. Six PHP-FPM workers each processed twelve requests of 128 definitions. Eight compiled containers agreed with their builders on 72 services with two replacements each.

In a negative control, reporting no replacement for every service passed the original suite and broke seven new tests. Forcing the first key to be the replacement caused recursive construction in the circular setter retry test. Treating every argument as literal caused 11 errors and four failures in the original suite. Skipping only the conditional scans broke the alias behavior test. With the correct implementation, all 2,247 upstream DI tests matched with 4,974 assertions and ten unchanged optional skips.

### Service publication measurements

Run the [benchmark](benchmarks/di-runtime-withers.php) with `python3 rust/tools/benchmark-json-controller.py --container-runtime-withers --rounds 31 --iterations 4096` and repeat with `--preload-compiler`. These are median microseconds for a complete warm `ContainerBuilder::get()` creating a non-shared service on PHP 8.5.6 with OPcache on macOS arm64. PHP uses the pinned revision `42c5c3beed`. The last column uses separate alternating runs against the preceding native build at `6de5f80e48` without preload.

The first and last cases replace the instance at the indicated end of the sequence. The parameter and reference workloads resolve an argument on the first call and every fourth call after that. In the initial implementation the single-call cases were about 4.6% slower than the previous extension. Identifying unconditional arguments eliminated the two redundant traversals and brought those medians below the previous build.

| Calls | PHP µs | Extension µs | Saved | Preloaded PHP µs | Preloaded extension µs | Saved with preload | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| setters 1 | 2.054 | 1.394 | 32.12% | 2.016 | 1.406 | 30.26% | 24.30% |
| setters 8 | 6.943 | 2.424 | 65.08% | 6.849 | 2.431 | 64.51% | 60.94% |
| setters 64 | 45.688 | 10.284 | 77.49% | 45.147 | 10.262 | 77.27% | 74.85% |
| setters 256 | 178.299 | 37.562 | 78.93% | 176.237 | 37.505 | 78.72% | 76.46% |
| first 1 | 2.104 | 1.458 | 30.73% | 2.069 | 1.470 | 28.96% | 23.17% |
| first 8 | 7.056 | 2.505 | 64.50% | 6.947 | 2.517 | 63.77% | 60.40% |
| first 64 | 45.864 | 10.389 | 77.35% | 45.465 | 10.393 | 77.14% | 74.59% |
| first 256 | 179.310 | 37.857 | 78.89% | 176.776 | 37.935 | 78.54% | 76.33% |
| last 1 | 2.089 | 1.453 | 30.41% | 2.067 | 1.467 | 29.03% | 23.56% |
| last 8 | 7.011 | 2.502 | 64.31% | 6.936 | 2.513 | 63.77% | 60.19% |
| last 64 | 45.771 | 10.404 | 77.27% | 45.225 | 10.423 | 76.95% | 74.59% |
| last 256 | 179.409 | 37.950 | 78.85% | 176.820 | 37.938 | 78.54% | 76.30% |
| strings 1 | 2.076 | 1.384 | 33.32% | 2.043 | 1.404 | 31.27% | 24.03% |
| strings 8 | 7.182 | 2.440 | 66.02% | 7.111 | 2.447 | 65.59% | 60.09% |
| strings 64 | 47.676 | 10.366 | 78.26% | 47.061 | 10.362 | 77.98% | 73.79% |
| strings 256 | 185.781 | 37.940 | 79.58% | 184.958 | 38.091 | 79.41% | 75.49% |
| parameters 1 | 2.413 | 2.033 | 15.77% | 2.397 | 2.023 | 15.61% | 4.52% |
| parameters 8 | 7.766 | 3.750 | 51.71% | 7.666 | 3.714 | 51.56% | 43.90% |
| parameters 64 | 52.010 | 20.412 | 60.75% | 51.258 | 20.132 | 60.72% | 53.68% |
| parameters 256 | 203.620 | 77.773 | 61.80% | 201.062 | 76.617 | 61.89% | 54.72% |
| references 1 | 2.301 | 1.837 | 20.18% | 2.286 | 1.835 | 19.73% | 7.46% |
| references 8 | 7.554 | 3.317 | 56.09% | 7.479 | 3.298 | 55.90% | 48.08% |
| references 64 | 50.503 | 17.025 | 66.29% | 49.964 | 16.879 | 66.22% | 59.24% |
| references 256 | 197.997 | 64.615 | 67.37% | 195.622 | 63.742 | 67.42% | 60.42% |

## Resolving service arguments

[ContainerBuilder](../src/Symfony/Component/DependencyInjection/ContainerBuilder.php) delegates nonempty arrays in `doResolveServices()` to a [Rust scan](src/dependency_injection/runtime_resolution.rs). Literal subtrees need no assignment. Ordinary references use the original lookup order of inline services, private services and shared instances. Ordinary parameters come from the current bag and keep their contents, including nulls, arrays and unexpanded placeholders. The adapter checks the concrete classes and their declared properties before borrowing any entry. All borrowed pointers expire before PHP resumes.

One unresolved argument can run a factory or a deprecation handler that changes later services. Rust then discards **all** speculative lookups and gives PHP the original active entries in order. The subset includes a final literal when the loop variable needs to release its previous value. For a single dependency at the end of a literal sequence, the adapter returns just its key. This avoids allocating an intermediate array, which made the smallest deferred case slower in the first measurements.

PHP handles custom methods, lazy arguments, environment placeholders, deprecated or required parameters, and missing values. The first read through an environment parameter bag binds its namespace lookup in PHP. The extension only takes over once the Zend call cache confirms the built-in function. [Two isolated checks](integration/di-runtime-binding.php) declare a local function before or after that first read. The scan defers mutable slots, sparse arrays, exhausted cursors and nested work beyond 32 levels or a budget of 65,536 entries to PHP. PHP also handles calls with execution observers.

[Eleven additional tests](tests/RuntimeResolutionTest.php) cover keys, array cursors, mutation, object identity, callbacks, errors and lazy construction. The [integration check](integration/di-runtime-resolution.php) exercises the native decisions and releases 4,096 replacements. Telling the adapter that all inputs were literal caused 77 errors and 35 failures in the original DI suite. With the implementation enabled, the same 2,247 cases and 4,974 assertions matched in PHP and Rust with ten unchanged optional skips. A separate local comparison of 4,096 generated arrays agreed with the reference in 16 combinations of backend, preload and PHP build. Six PHP-FPM workers each matched twelve requests of 128 arrays.

### Service argument measurements

Run the [benchmark](benchmarks/di-runtime-resolution.php) with `python3 rust/tools/benchmark-json-controller.py --container-runtime-resolution --rounds 31 --iterations 4096` and repeat with `--preload-compiler`. These are median microseconds per complete warm `resolveServices()` call on macOS arm64, PHP 8.5.6 with OPcache, against PHP at `42c5c3beed`. The last column uses separate alternating runs against the previous native build at `0ec8a50a46` without preload. Mixed and deferred inputs append one service to the indicated literal count. The deferred service uses a custom PHP reference. Application startup and compiled factory performance are separate measurements.

| Input | PHP µs | Extension µs | Saved | Preloaded PHP µs | Preloaded extension µs | Saved with preload | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| literal 1 | 0.188 | 0.097 | 48.58% | 0.186 | 0.097 | 47.75% | 47.80% |
| literal 8 | 0.868 | 0.111 | 87.25% | 0.871 | 0.112 | 87.11% | 87.22% |
| literal 64 | 6.246 | 0.238 | 96.20% | 6.213 | 0.240 | 96.13% | 96.19% |
| literal 512 | 48.883 | 1.188 | 97.57% | 48.789 | 1.189 | 97.56% | 97.56% |
| nested 1 | 0.655 | 0.114 | 82.60% | 0.653 | 0.114 | 82.53% | 82.60% |
| nested 8 | 4.643 | 0.251 | 94.60% | 4.654 | 0.253 | 94.57% | 94.61% |
| nested 64 | 36.628 | 1.307 | 96.43% | 36.628 | 1.309 | 96.43% | 96.43% |
| nested 512 | 293.841 | 9.732 | 96.69% | 294.122 | 9.730 | 96.69% | 96.70% |
| mixed 1 | 0.466 | 0.159 | 65.80% | 0.463 | 0.160 | 65.43% | 64.92% |
| mixed 8 | 1.170 | 0.189 | 83.87% | 1.168 | 0.189 | 83.82% | 83.81% |
| mixed 64 | 6.716 | 0.469 | 93.02% | 6.701 | 0.467 | 93.03% | 93.03% |
| mixed 512 | 50.855 | 2.441 | 95.20% | 50.802 | 2.422 | 95.23% | 95.22% |
| shared 1 | 0.350 | 0.152 | 56.65% | 0.342 | 0.154 | 54.80% | 54.25% |
| shared 8 | 2.162 | 0.403 | 81.38% | 2.134 | 0.402 | 81.15% | 80.57% |
| shared 64 | 16.613 | 1.775 | 89.31% | 16.372 | 1.774 | 89.16% | 88.81% |
| shared 512 | 132.290 | 10.699 | 91.91% | 130.428 | 10.698 | 91.80% | 91.52% |
| parameters 1 | 0.347 | 0.162 | 53.48% | 0.349 | 0.161 | 53.94% | 53.25% |
| parameters 8 | 2.159 | 0.484 | 77.58% | 2.182 | 0.483 | 77.85% | 77.70% |
| parameters 64 | 16.565 | 2.280 | 86.24% | 16.735 | 2.278 | 86.39% | 86.32% |
| parameters 512 | 131.794 | 14.725 | 88.83% | 133.299 | 14.671 | 88.99% | 88.97% |
| deferred 1 | 0.489 | 0.433 | 11.40% | 0.483 | 0.441 | 8.63% | 8.99% |
| deferred 8 | 1.197 | 0.462 | 61.40% | 1.194 | 0.469 | 60.73% | 61.20% |
| deferred 64 | 6.743 | 0.732 | 89.14% | 6.725 | 0.748 | 88.88% | 89.16% |
| deferred 512 | 50.866 | 2.702 | 94.69% | 50.840 | 2.690 | 94.71% | 94.71% |

## Environment variables in overwritten services

During [extension merging](../src/Symfony/Component/DependencyInjection/Compiler/MergeExtensionConfigurationPass.php), a bundle can supply a service that an application definition or alias will replace. Its environment variables still contribute to the container's usage counters. The [Rust scan](src/dependency_injection/extension_merge.rs) selects entries by key and object identity. It recognizes shared keys at the same position after a copy-on-write update and looks up moved entries by their PHP key, including negative integers and numeric strings.

PHP keeps the original snapshot until the loop finishes. The scan includes the last live entry so the loop variable keeps it alive during restoration. PHP checks each candidate again before serialization. This keeps the final entry out of the counters when it was included only for its lifetime. The `finally` block also releases the snapshot in the original order if environment resolution throws. References that a serializer could rebind and custom builders use the original traversal. [Restoration](#restoring-services-after-loading-extensions) reads the live container after all these callbacks.

[Seven additional tests](tests/ExtensionOverridesTest.php) check the counters, mutations, repeated objects, reference rebinding, destruction order and an exception during environment lookup. The [integration check](integration/di-extension-overrides.php) compares the selection with PHP for all 4,096 combinations of six slots that are deleted, unchanged, replaced or aliased. It checks both this scan and alias ordering on PHP's immutable empty array. Returning that array as a mutable reference-counted value previously caused a crash on release.

In local checks, forcing an empty selection broke two upstream tests and all seven additional ones. PHP 8.5.6 and debug PHP 8.5.14 with and without OPcache preload matched all 2,247 upstream DI cases with 4,974 assertions and ten unchanged optional skips. Each of the four configurations also returned and released 65,536 pairs of empty results. In a separate comparison, 4,096 generated bundle configurations agreed across two merges on serialization order, environment counters, service identity, keys and aliases. The PHP reference, checkout, extension and extension with this operation disabled all agreed. Six private PHP-FPM workers each handled twelve requests of 128 configurations.

### Override scan measurements

Repeat the [extension merge benchmark](benchmarks/di-extension-merge.php) with `python3 rust/tools/benchmark-json-controller.py --container-extension-merge --rounds 31 --iterations 4096` and again with `--preload-compiler`. The table shows median microseconds for the entire pass on macOS arm64 with PHP 8.5.6 and OPcache. The PHP reference is `42c5c3beed`. The last column uses separate alternating runs against the previous extension and pass at `50fe0ae7ae` without preload.

| Case | PHP µs | Extension µs | Saved | Preloaded PHP µs | Preloaded extension µs | Saved with preload | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| services 8 | 1.859 | 0.565 | 69.62% | 1.901 | 0.562 | 70.43% | 19.74% |
| services 32 | 5.868 | 0.861 | 85.32% | 6.009 | 0.859 | 85.70% | 47.69% |
| services 128 | 21.677 | 2.059 | 90.50% | 22.223 | 2.061 | 90.72% | 61.88% |
| services 1024 | 172.415 | 13.125 | 92.39% | 175.914 | 13.075 | 92.57% | 67.73% |
| aliases 8 | 3.152 | 0.740 | 76.53% | 3.198 | 0.734 | 77.03% | 13.70% |
| aliases 32 | 11.098 | 1.619 | 85.41% | 11.235 | 1.617 | 85.61% | 29.83% |
| aliases 128 | 42.030 | 4.917 | 88.30% | 42.557 | 4.915 | 88.45% | 38.02% |
| aliases 1024 | 342.669 | 37.642 | 89.02% | 346.120 | 37.491 | 89.17% | 40.45% |
| active 8 | 8.402 | 5.612 | 33.20% | 8.457 | 5.604 | 33.73% | 1.58% |
| active 32 | 12.438 | 6.112 | 50.86% | 12.551 | 6.116 | 51.27% | 10.81% |
| active 128 | 28.357 | 8.324 | 70.64% | 28.867 | 8.281 | 71.31% | 27.66% |
| active 1024 | 180.215 | 30.332 | 83.17% | 184.233 | 30.299 | 83.55% | 46.97% |
| overrides 8 | 12.212 | 7.838 | 35.82% | 12.275 | 7.850 | 36.05% | 0.24% |
| overrides 32 | 20.206 | 9.230 | 54.32% | 20.401 | 9.220 | 54.81% | 6.71% |
| overrides 128 | 51.775 | 14.737 | 71.54% | 52.319 | 14.738 | 71.83% | 16.00% |
| overrides 1024 | 352.277 | 70.677 | 79.94% | 355.751 | 70.513 | 80.18% | 25.63% |

All 16 workloads improved against pinned PHP with either preload policy. With one active bundle and 1,024 initial services, the pass took 46.97% less time than the previous native build. The difference for eight services with overrides was 0.24%, too small to establish a reliable gain. This comparison covers compilation only.

## Restoring services after loading extensions

[MergeExtensionConfigurationPass](../src/Symfony/Component/DependencyInjection/Compiler/MergeExtensionConfigurationPass.php) gives the application's original service definitions and aliases precedence over those supplied by bundles. PHP loads each extension and counts environment variables in overwritten definitions. Serializing a definition can itself change a service, so the [Rust comparison](src/dependency_injection/extension_merge.rs) reads the live builder only after this work finishes.

An unchanged object can skip its setter if the opposite map and the removed service IDs both lack that key. Rust checks the setter's ID constraints and alias targets. It returns the changed definitions and aliases in their original order. PHP applies them through the usual setters. An empty result means the configuration already has the requested state.

The helper returns null to keep the full PHP path for custom builders, compiled containers, observers, a local `strcspn`, references, sparse or numeric source keys, invalid IDs and custom or lazy aliases. Replacing the last owner of an object could invoke a destructor that modifies a later service. Rust requires another owner for each displaced object and falls back if it would displace the same object twice. No plan or borrowed object survives the call.

### Extension merge checks

[Eight additional tests](tests/ExtensionMergeTest.php) cover crossovers between aliases and services, service order, serialization failures, destructors, custom setters and casts, invalid aliases, compiled builders and numeric keys. [Integration checks](integration/di-extension-merge.php) also verify the selected entries, fallback decisions and 4,096 releases. In a separate process, forcing an empty restoration plan broke four upstream tests and all eight new ones.

On macOS arm64, PHP 8.5.6 and debug PHP 8.5.14 agreed on 2,247 original DI tests, 4,974 assertions and ten unchanged optional skips with and without preload. In a separate comparison, 4,096 generated configurations were each merged twice with the PHP reference, the current PHP code, the extension and the extension with this helper disabled. All sixteen runs agreed on original object identity, service order, aliases and removed IDs. Six private PHP-FPM workers each matched twelve requests of 128 configurations. Eight compiled builders and their dumped containers agreed on 72 services and the restored alias.

### Extension merge measurements

Run `python3 rust/tools/benchmark-json-controller.py --container-extension-merge --rounds 31 --iterations 4096` and repeat with `--preload-compiler`. The [benchmark](benchmarks/di-extension-merge.php) warms each builder, then repeats the complete pass. The services case registers the given number of services. The aliases case also adds an alias for each service. The active case loads one bundle. The overrides case includes aliases and the bundle replaces one service and one alias. It checks identity and order outside the timed loop.

Median times below are microseconds per pass on macOS arm64 with PHP 8.5.6 and OPcache. Each PHP comparison uses `42c5c3beed` and the same preload policy. The last column uses separate alternating runs against the extension and pass at `921f226f00` without preload.

| Case | PHP µs | Extension µs | Saved | Preloaded PHP µs | Preloaded extension µs | Saved with preload | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| services 8 | 1.864 | 0.706 | 62.10% | 1.904 | 0.701 | 63.22% | 62.28% |
| services 32 | 5.878 | 1.650 | 71.92% | 6.009 | 1.646 | 72.62% | 71.96% |
| services 128 | 21.690 | 5.400 | 75.11% | 22.194 | 5.396 | 75.69% | 75.16% |
| services 1024 | 172.565 | 40.771 | 76.37% | 176.280 | 40.703 | 76.91% | 76.45% |
| aliases 8 | 3.158 | 0.851 | 73.04% | 3.197 | 0.846 | 73.53% | 73.05% |
| aliases 32 | 11.104 | 2.318 | 79.12% | 11.214 | 2.312 | 79.38% | 79.09% |
| aliases 128 | 42.005 | 7.914 | 81.16% | 42.552 | 7.892 | 81.45% | 81.23% |
| aliases 1024 | 343.012 | 63.026 | 81.63% | 346.129 | 62.944 | 81.81% | 81.59% |
| active 8 | 8.406 | 5.748 | 31.63% | 8.439 | 5.725 | 32.16% | 9.96% |
| active 32 | 12.410 | 6.844 | 44.85% | 12.541 | 6.883 | 45.12% | 33.30% |
| active 128 | 28.326 | 11.534 | 59.28% | 28.892 | 11.470 | 60.30% | 56.11% |
| active 1024 | 180.514 | 57.175 | 68.33% | 184.652 | 57.053 | 69.10% | 67.94% |
| overrides 8 | 12.190 | 7.883 | 35.33% | 12.316 | 7.855 | 36.22% | 14.06% |
| overrides 32 | 20.189 | 9.846 | 51.23% | 20.423 | 9.845 | 51.80% | 42.69% |
| overrides 128 | 51.924 | 17.643 | 66.02% | 52.258 | 17.631 | 66.26% | 63.62% |
| overrides 1024 | 354.397 | 95.875 | 72.95% | 356.151 | 95.499 | 73.19% | 72.52% |

All 16 cases improved under both preload policies. With 128 services and 128 aliases, restoring the application's overrides took 66.02% less time than the PHP reference and 63.62% less than the previous extension. These timings cover this pass alone.

## Extensions that implement compiler passes

[ExtensionCompilerPass](../src/Symfony/Component/DependencyInjection/Compiler/ExtensionCompilerPass.php) runs an extension automatically when it implements `CompilerPassInterface` and the same object has no explicit place in the compiler schedule. Registering an extension at a specific priority leaves it to the compiler. Two objects with equal properties can have different schedules.

The [Rust selector](src/dependency_injection/extension_passes.rs) shares the [compiler pass ordering code](#compiler-pass-order). With one extension it checks object identity directly. With more, it builds a temporary index the first time it sees an extension that can run. Two bitmaps cover two groups of 1,024 object handles each. A set stores any additional handles. This keeps storage independent of the highest handle. The last matching and nonmatching classes are remembered only during that call.

The [Zend adapter](src/zend_bridge.c) returns an empty array when nothing can run. Otherwise it returns the original pass list and a string of `0` and `1` bytes in extension order. PHP keeps the pass list alive while iterating the original extensions. A callback may replace services, reenter the compiler, change later priorities or throw. The next invocation reads the new state. Rust never owns an application object across calls.

PHP initializes the compiler and binds the sorting functions on first use. Custom builders, compilers and configurations keep their original getters. Mutable entries, sparse lists, an overridden `in_array` and calls under an observer also use PHP. The native interface check leaves lazy objects uninitialized.

### Extension pass checks

[Nine additional tests](tests/ExtensionPassesTest.php) cover explicit priorities, repeated aliases, equal objects, callback order, reentrancy, exceptions, references and object lifetime. The [integration checks](integration/di-extension-passes.php) cover merge pass replacement, lazy extensions, separated object handles, 4,096 releases and a replacement for the global `in_array` function. Making the native helper always report an empty schedule broke the original `ExtensionCompilerPassTest::testProcess` and all nine additional tests with and without preload.

A local comparison processed 4,096 generated schedules twice with mutations between calls. Pinned PHP, this checkout with and without the extension, and the extension with only this helper disabled agreed on callbacks, exceptions and final state. Both release and debug PHP ran with and without preload. Eight builders and their dumped containers produced the same 72 services in the expected order relative to a marker pass. Six private PHP-FPM workers each served twelve requests with 128 generated schedules per request. Each worker kept its process ID and matched the PHP reference.

### Extension pass measurements

Run `python3 rust/tools/benchmark-json-controller.py --container-extension-passes --rounds 31 --iterations 4096` and repeat with `--preload-compiler`. The [benchmark](benchmarks/di-extension-passes.php) reuses the builder and times the pass including callbacks. It checks the schedule before timing and each extension's call count afterwards. Plain extensions have a process method but lack the interface. Automatic extensions all run. Scheduled extensions have explicit priorities. Mixed lists alternate automatic, plain and explicitly scheduled entries. Duplicate lists register each extension in two phases. The distant case allocates 4,096 other objects before registering extensions and gives every other extension an explicit priority.

The table reports median microseconds per pass on macOS arm64 with PHP 8.5.6 and OPcache. Savings use Symfony `42c5c3beed` with the same preload policy. The last column compares the pass and extension with `c63db683f1` in separate runs without preload.

| Case | PHP µs | Extension µs | Saved | Preloaded PHP µs | Preloaded extension µs | Saved with preload | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| empty 0 | 0.993 | 0.106 | 89.36% | 0.994 | 0.105 | 89.41% | 71.02% |
| plain 1 | 1.005 | 0.112 | 88.91% | 1.007 | 0.112 | 88.91% | 69.92% |
| plain 8 | 1.111 | 0.126 | 88.68% | 1.110 | 0.126 | 88.67% | 73.33% |
| plain 64 | 1.865 | 0.238 | 87.22% | 1.855 | 0.238 | 87.16% | 80.33% |
| plain 256 | 4.363 | 0.604 | 86.15% | 4.358 | 0.604 | 86.14% | 83.67% |
| automatic 1 | 1.171 | 0.438 | 62.58% | 1.173 | 0.439 | 62.58% | 17.67% |
| automatic 8 | 2.388 | 0.855 | 64.21% | 2.392 | 0.853 | 64.35% | 50.82% |
| automatic 64 | 11.936 | 3.569 | 70.10% | 11.915 | 3.559 | 70.13% | 68.41% |
| automatic 256 | 44.635 | 12.737 | 71.46% | 44.672 | 12.758 | 71.44% | 71.31% |
| scheduled 1 | 1.046 | 0.129 | 87.63% | 1.044 | 0.130 | 87.56% | 68.55% |
| scheduled 8 | 1.547 | 0.270 | 82.52% | 1.540 | 0.269 | 82.51% | 69.43% |
| scheduled 64 | 9.459 | 0.576 | 93.91% | 9.456 | 0.575 | 93.92% | 93.40% |
| scheduled 256 | 91.988 | 1.589 | 98.27% | 91.932 | 1.591 | 98.27% | 98.24% |
| mixed 1 | 1.167 | 0.436 | 62.60% | 1.166 | 0.437 | 62.55% | 17.51% |
| mixed 8 | 1.708 | 0.738 | 56.79% | 1.704 | 0.740 | 56.61% | 30.15% |
| mixed 64 | 7.911 | 2.491 | 68.51% | 7.884 | 2.496 | 68.34% | 65.35% |
| mixed 256 | 47.290 | 8.402 | 82.23% | 47.203 | 8.434 | 82.13% | 81.87% |
| duplicate 1 | 1.082 | 0.137 | 87.38% | 1.079 | 0.137 | 87.34% | 67.72% |
| duplicate 8 | 1.641 | 0.294 | 82.08% | 1.629 | 0.293 | 81.99% | 67.90% |
| duplicate 64 | 9.932 | 0.714 | 92.82% | 9.921 | 0.712 | 92.82% | 92.06% |
| duplicate 256 | 93.643 | 2.188 | 97.66% | 93.374 | 2.181 | 97.66% | 97.61% |
| distant 1 | 1.047 | 0.130 | 87.59% | 1.043 | 0.130 | 87.51% | 68.55% |
| distant 8 | 1.996 | 0.788 | 60.50% | 1.994 | 0.786 | 60.59% | 41.09% |
| distant 64 | 11.904 | 2.867 | 75.91% | 11.893 | 2.865 | 75.91% | 74.41% |
| distant 256 | 87.414 | 9.941 | 88.63% | 87.301 | 9.939 | 88.62% | 88.51% |

All 25 cases took less time than pinned PHP in both modes. With 256 explicitly scheduled extensions, this pass saved 98.27% without preload and 98.27% with preload. Compared with the previous extension, 25 of 25 cases improved. These timings do not measure a complete request.

The first index used one bitmap. With eight extensions and two distant groups of handles, it made many insertions into the set. In 21 alternating rounds the two-range implementation with local interface reuse reduced that median from 2.002 to 0.773 microseconds.

The shared ordering code also passed all 14 [compiler pass order measurements](#compiler-pass-order-measurements) against pinned PHP in 21 rounds of 8,000 iterations.

## Definition errors

[DefinitionErrorExceptionPass](../src/Symfony/Component/DependencyInjection/Compiler/DefinitionErrorExceptionPass.php) decides which service errors stop compilation and which can wait until a service is requested. PHP still evaluates the message, throws the exception and clears the pass state.

The [definition scanner](src/dependency_injection.rs) assigns nested errors and references to their outer service. The last error under a service takes its place without changing registration order. The [Rust traversal](src/dependency_injection/definition_errors.rs) walks incoming references in that order, provisionally marking a service as deferred while visiting its consumers. This preserves Symfony's handling of cycles. A strict reference wins over a deferred one from the same consumer. A chain stores each incoming reference inline and uses an explicit stack.

The [Zend adapter](src/zend_bridge.c) returns the last non-excluded service ID or a sentinel when the traversal visits no service. For a blocking error the result also identifies the owning service and the actual definition. If evaluating the message can run application code, the original PHP traversal handles the entire pass. This also applies to custom methods, a namespaced override of `reset()` and graphs beyond the scan limits of depth 48, 65,536 values per service or 1,048,576 values or table slots overall.

### Definition error checks

[Nine additional tests](tests/DefinitionErrorsTest.php) cover nested errors, duplicate references, numeric IDs, cycles, callbacks and reuse. The [integration checks](integration/di-definition-errors.php) exercise changes between calls, lazy objects, the scan limits and 4,096 releases. Returning success unconditionally broke two original tests and eight additional tests in each preload mode. Rust tests compare the iterative walk to the recursive algorithm on 531,441 four-service graphs and exercise a chain of 65,536 services.

A local comparison processed 4,096 generated graphs twice with changes between calls. Pinned PHP, this checkout with and without the extension, and the extension with only this helper disabled agreed on messages, callbacks, warnings and remaining state. Both release and debug PHP ran with and without preload. Eight builders and their dumped containers agreed on 72 successful lookups and 72 deferred failures.

### Definition error measurements

Run `python3 rust/tools/benchmark-json-controller.py --container-definition-errors --rounds 31 --iterations 4096` and repeat with `--preload-compiler`. The [benchmark](benchmarks/di-definition-errors.php) reuses the pass and builder for each graph of 1, 8 or 64 consumers plus the target. The timer includes catching an expected exception. The benchmark checks the native selection before timing and the exception count and message afterwards.

The table reports median microseconds per pass on macOS arm64 with PHP 8.5.6 and OPcache. Savings use Symfony `42c5c3beed` with the same preload policy. The last column compares the pass and extension with `8b272aeb6a` in separate runs without preload.

| Case | PHP µs | Extension µs | Saved | Preloaded PHP µs | Preloaded extension µs | Saved with preload | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| plain 1 | 1.851 | 0.300 | 83.78% | 1.799 | 0.302 | 83.24% | 84.10% |
| plain 8 | 5.790 | 0.590 | 89.81% | 5.606 | 0.592 | 89.44% | 89.87% |
| plain 64 | 37.219 | 2.915 | 92.17% | 35.931 | 2.919 | 91.88% | 92.19% |
| chain 1 | 2.053 | 0.356 | 82.68% | 2.011 | 0.358 | 82.22% | 83.10% |
| chain 8 | 7.329 | 0.793 | 89.18% | 7.155 | 0.796 | 88.87% | 89.25% |
| chain 64 | 49.441 | 4.460 | 90.98% | 48.323 | 4.495 | 90.70% | 91.03% |
| tagged 1 | 2.100 | 0.368 | 82.47% | 2.053 | 0.369 | 82.01% | 82.83% |
| tagged 8 | 7.361 | 0.804 | 89.07% | 7.202 | 0.808 | 88.78% | 89.14% |
| tagged 64 | 49.577 | 4.442 | 91.04% | 48.240 | 4.447 | 90.78% | 91.04% |
| runtime 1 | 2.300 | 0.416 | 81.94% | 2.249 | 0.417 | 81.48% | 82.37% |
| runtime 8 | 8.268 | 0.967 | 88.30% | 8.115 | 0.971 | 88.03% | 88.31% |
| runtime 64 | 55.626 | 5.238 | 90.58% | 54.495 | 5.240 | 90.39% | 90.63% |
| uninitialized 1 | 2.322 | 0.415 | 82.12% | 2.273 | 0.416 | 81.72% | 82.59% |
| uninitialized 8 | 8.288 | 0.968 | 88.32% | 8.124 | 0.969 | 88.07% | 88.37% |
| uninitialized 64 | 55.652 | 5.195 | 90.66% | 54.510 | 5.186 | 90.49% | 90.72% |
| cycle 1 | 2.581 | 0.446 | 82.74% | 2.541 | 0.447 | 82.43% | 83.07% |
| cycle 8 | 8.525 | 1.024 | 87.99% | 8.362 | 1.029 | 87.70% | 88.03% |
| cycle 64 | 55.919 | 5.312 | 90.50% | 54.766 | 5.321 | 90.28% | 90.55% |
| nested 1 | 2.827 | 0.459 | 83.76% | 2.779 | 0.460 | 83.45% | 84.03% |
| nested 8 | 8.764 | 1.009 | 88.49% | 8.618 | 1.011 | 88.26% | 88.55% |
| nested 64 | 56.197 | 5.234 | 90.69% | 55.072 | 5.235 | 90.49% | 90.71% |
| mixed 1 | 2.912 | 0.984 | 66.20% | 2.884 | 0.985 | 65.84% | 66.94% |
| mixed 8 | 8.820 | 1.517 | 82.80% | 8.673 | 1.522 | 82.45% | 82.92% |
| mixed 64 | 56.115 | 5.800 | 89.66% | 54.868 | 5.757 | 89.51% | 89.78% |
| wrapper 1 | 2.714 | 0.958 | 64.71% | 2.750 | 0.956 | 65.23% | 66.49% |
| wrapper 8 | 9.256 | 1.627 | 82.43% | 9.309 | 1.626 | 82.53% | 82.73% |
| wrapper 64 | 61.199 | 6.789 | 88.91% | 61.413 | 6.707 | 89.08% | 89.03% |
| strict 1 | 2.622 | 0.938 | 64.23% | 2.637 | 0.938 | 64.41% | 65.81% |
| strict 8 | 8.546 | 1.493 | 82.53% | 8.541 | 1.497 | 82.47% | 82.90% |
| strict 64 | 55.779 | 5.761 | 89.67% | 55.148 | 5.688 | 89.69% | 89.79% |

All 30 cases took less time than pinned PHP in both modes. For a chain of 64 consumers with a deferred error, the pass saved 90.58% without preload and 90.39% with preload. Compared with the previous extension, 30 of 30 cases improved. These figures cover this compiler pass alone.

## References to private services

[AliasDeprecatedPublicServicesPass](../src/Symfony/Component/DependencyInjection/Compiler/AliasDeprecatedPublicServicesPass.php) moves a public definition tagged `container.private` to an internal ID such as `.container.private.legacy`. Direct access through the public alias still emits the package's deprecation notice. References injected by the container use the internal ID and stay silent.

With no aliases, the [definition scanner](src/dependency_injection.rs) can skip the recursive pass while preserving the last non-excluded service ID. With active aliases, [Rust](src/dependency_injection/private_references.rs) selects keys in the arguments, properties and method calls of one definition at a time. A scalar key identifies a reference. A pair of a key and a list of changes describes a nested array. PHP creates distinct references with the original invalid-reference behavior. The input array may contain holes, negative keys and arbitrary byte strings.

The planner visits at most 65,536 array slots per definition and accepts nested arrays up to depth 48. The [Zend adapter](src/zend_bridge.c) checks for custom classes, weak references, dynamic properties and typed references carrying attributes. Such a reference can release an object that changes a later field. PHP then processes the definition in order. Factories, configurators and custom argument wrappers also retain their PHP traversal when aliases need replacement.

### Private reference checks

[Seven additional tests](tests/PrivateReferencesTest.php) cover repeated and nested references, exclusion, custom callbacks, factories, numeric service IDs and reuse after an exception. The [integration check](integration/di-private-references.php) verifies plans, limits, lazy objects, changes from a weak map destructor and 4,096 releases. Forcing the helper to skip all replacements caused the original `testReferencingDeprecatedPublicService` to emit a deprecation and six supplemental tests to fail in each preload mode.

A local check processed 4,096 generated graphs twice, changing services between calls. Callback order, object identity, warnings, current IDs and partial state after exceptions matched across pinned PHP, this checkout with and without the extension, and the extension with only this helper disabled. Both release and debug PHP ran with and without preload. Eight builders and their dumped containers agreed for 72 readers. Each public lookup emitted one deprecation and each injected dependency remained silent.

### Private reference measurements

Run `python3 rust/tools/benchmark-json-controller.py --container-private-references --rounds 31 --iterations 4096` and repeat with `--preload-compiler`. The [benchmark](benchmarks/di-private-references.php) times one pass per fresh container with 1, 8 or 64 consumers. It checks service placement, alias deprecation, reference identity, destination and invalid-reference behavior outside the timer. The first three groups have no public service to move. The absent group refers to a different service. The mixed case changes arguments, properties and method calls together.

The table reports median microseconds per pass on macOS arm64 with PHP 8.5.6 and OPcache. Savings use Symfony `42c5c3beed` with the same preload policy. The last column compares the pass and extension with `4f6e8d559e` in separate runs without preload.

| Case | PHP µs | Extension µs | Saved | Preloaded PHP µs | Preloaded extension µs | Saved with preload | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| plain 1 | 1.919 | 0.408 | 78.76% | 1.906 | 0.400 | 79.01% | 78.99% |
| plain 8 | 5.790 | 0.713 | 87.68% | 5.733 | 0.698 | 87.82% | 87.42% |
| plain 64 | 35.347 | 3.180 | 91.00% | 35.085 | 3.135 | 91.06% | 90.89% |
| untagged 1 | 2.086 | 0.413 | 80.18% | 2.061 | 0.408 | 80.22% | 80.46% |
| untagged 8 | 6.893 | 0.807 | 88.30% | 6.844 | 0.794 | 88.40% | 88.31% |
| untagged 64 | 44.782 | 3.825 | 91.46% | 44.306 | 3.746 | 91.54% | 91.49% |
| private 1 | 2.292 | 0.542 | 76.35% | 2.273 | 0.534 | 76.49% | 75.69% |
| private 8 | 7.073 | 0.933 | 86.81% | 7.041 | 0.920 | 86.94% | 86.60% |
| private 64 | 45.064 | 3.934 | 91.27% | 44.547 | 3.882 | 91.29% | 91.19% |
| absent 1 | 3.043 | 1.734 | 43.00% | 2.987 | 1.681 | 43.74% | 42.27% |
| absent 8 | 7.812 | 2.871 | 63.25% | 7.789 | 2.856 | 63.34% | 62.82% |
| absent 64 | 46.032 | 12.318 | 73.24% | 45.551 | 12.260 | 73.08% | 72.54% |
| argument 1 | 2.943 | 2.003 | 31.94% | 2.936 | 1.946 | 33.71% | 32.17% |
| argument 8 | 8.166 | 5.508 | 32.55% | 8.129 | 5.333 | 34.39% | 32.36% |
| argument 64 | 48.853 | 32.543 | 33.39% | 48.571 | 31.652 | 34.83% | 32.67% |
| property 1 | 2.948 | 2.003 | 32.07% | 2.940 | 1.934 | 34.23% | 31.53% |
| property 8 | 8.281 | 5.487 | 33.74% | 8.190 | 5.379 | 34.33% | 31.33% |
| property 64 | 49.514 | 32.827 | 33.70% | 48.894 | 32.283 | 33.97% | 32.08% |
| method 1 | 3.302 | 2.163 | 34.48% | 3.315 | 2.105 | 36.51% | 32.09% |
| method 8 | 10.958 | 6.672 | 39.11% | 10.967 | 6.545 | 40.32% | 35.58% |
| method 64 | 72.231 | 42.014 | 41.83% | 70.937 | 41.157 | 41.98% | 37.34% |
| mixed 1 | 3.741 | 2.748 | 26.54% | 3.740 | 2.673 | 28.53% | 24.61% |
| mixed 8 | 14.234 | 10.964 | 22.97% | 14.142 | 10.819 | 23.50% | 19.37% |
| mixed 64 | 98.178 | 76.993 | 21.58% | 95.866 | 75.167 | 21.59% | 17.48% |
| nested 1 | 3.188 | 2.285 | 28.34% | 3.192 | 2.230 | 30.13% | 27.97% |
| nested 8 | 10.056 | 7.870 | 21.74% | 10.025 | 7.586 | 24.34% | 22.87% |
| nested 64 | 64.284 | 50.957 | 20.73% | 63.369 | 49.882 | 21.28% | 20.88% |
| typed 1 | 2.977 | 2.042 | 31.40% | 2.980 | 1.987 | 33.34% | 31.42% |
| typed 8 | 8.259 | 5.585 | 32.38% | 8.192 | 5.511 | 32.73% | 30.57% |
| typed 64 | 49.052 | 33.290 | 32.13% | 48.657 | 32.857 | 32.47% | 30.87% |

All 30 cases took less time than pinned PHP in both modes. For 64 consumers with nested references, the pass saved 20.73% without preload and 21.28% with preload. Compared with the previous extension, 30 of 30 cases improved. These figures cover this compiler pass alone.

## Automatic aliases

[AutoAliasServicePass](../src/Symfony/Component/DependencyInjection/Compiler/AutoAliasServicePass.php) can select a service such as `mysql.read` from a tag with format `%db%.%role%`. The [Rust resolver](src/dependency_injection/auto_aliases.rs) looks up each candidate in the current definitions and aliases. A string selects a target, `false` skips a missing target and `null` hands the original format to PHP. This distinction preserves IDs such as `"0"`. PHP reads visibility and commits one change at a time. Later tags observe removals, changes made by getters and aliases created earlier in the pass.

The [Zend adapter](src/zend_bridge.c) leaves the first namespace calls to PHP and checks the parameter bag and regular expression state before handing Rust a borrowed view. The expansion preserves arbitrary bytes and escaped percent signs. It allows 16 levels, 128 substitutions and 65,536 bytes. PHP handles larger inputs, non-string parameters, environment lookups, deprecations, required values, custom builders and observers.

### Automatic alias checks

[Eight additional tests](tests/AutoAliasesTest.php) cover visibility, multiple tags, changes during traversal, custom callbacks, numeric and binary IDs, empty values and cycles. The [integration check](integration/di-auto-aliases.php) also exercises early and late namespace overrides, lazy objects and 4,096 definition releases. Forcing the helper to reject every candidate produced one error and two failures in the unchanged DI suite in each preload mode.

A local comparison ran 4,096 generated graphs twice, changing a parameter between passes. Results, warnings, callback order, partial changes and exceptions agreed after excluding the caller file and line in type errors. The 16 runs covered pinned PHP, this checkout in PHP, the extension, and the extension with only this helper disabled on release and debug PHP with and without preload. Eight compiled containers and their PHP dumps agreed on the target and object identity of 72 reader services.

### Automatic alias measurements

Run `python3 rust/tools/benchmark-json-controller.py --container-auto-aliases --rounds 31 --iterations 4096` and repeat with `--preload-compiler`. The [benchmark](benchmarks/di-auto-aliases.php) times one pass on each fresh container with 1, 8 or 64 source services. It checks native selection, alias count, visibility and unchanged definitions outside the timer. The plain case has no tags. The fallback case tries a missing target before a literal match.

The table reports median microseconds per pass on macOS arm64 with PHP 8.5.6 and OPcache. Savings use Symfony `42c5c3beed` with the same preload policy. The last column compares the pass and extension with `df157bee78` in separate runs without preload.

| Case | PHP µs | Extension µs | Saved | Preloaded PHP µs | Preloaded extension µs | Saved with preload | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| plain 1 | 0.207 | 0.115 | 44.32% | 0.206 | 0.115 | 44.44% | -0.13% |
| plain 8 | 0.483 | 0.125 | 74.11% | 0.480 | 0.123 | 74.34% | 0.06% |
| plain 64 | 2.498 | 0.249 | 90.05% | 2.490 | 0.245 | 90.17% | 3.07% |
| literal 1 | 0.669 | 0.460 | 31.21% | 0.657 | 0.457 | 30.37% | 9.49% |
| literal 8 | 3.988 | 2.848 | 28.59% | 3.958 | 2.842 | 28.19% | 11.22% |
| literal 64 | 30.438 | 21.844 | 28.23% | 30.134 | 21.792 | 27.68% | 12.49% |
| alias 1 | 0.690 | 0.445 | 35.53% | 0.677 | 0.449 | 33.63% | 15.13% |
| alias 8 | 4.250 | 2.920 | 31.31% | 4.214 | 2.928 | 30.51% | 15.16% |
| alias 64 | 31.920 | 21.945 | 31.25% | 31.731 | 21.839 | 31.17% | 17.13% |
| absent 1 | 0.436 | 0.207 | 52.49% | 0.429 | 0.207 | 51.78% | 29.17% |
| absent 8 | 2.131 | 0.888 | 58.34% | 2.094 | 0.884 | 57.77% | 37.82% |
| absent 64 | 15.480 | 6.168 | 60.15% | 15.256 | 6.174 | 59.53% | 41.03% |
| whole 1 | 0.992 | 0.560 | 43.49% | 0.985 | 0.562 | 42.95% | 29.76% |
| whole 8 | 6.489 | 3.603 | 44.48% | 6.436 | 3.612 | 43.87% | 32.95% |
| whole 64 | 49.945 | 27.729 | 44.48% | 49.566 | 27.630 | 44.26% | 33.82% |
| embedded 1 | 1.359 | 0.583 | 57.09% | 1.348 | 0.587 | 56.46% | 38.62% |
| embedded 8 | 9.404 | 3.993 | 57.54% | 9.286 | 3.994 | 56.99% | 40.77% |
| embedded 64 | 72.657 | 30.711 | 57.73% | 72.111 | 30.581 | 57.59% | 41.44% |
| multi 1 | 1.813 | 0.549 | 69.73% | 1.799 | 0.553 | 69.28% | 55.64% |
| multi 8 | 12.971 | 3.742 | 71.15% | 12.898 | 3.744 | 70.97% | 58.99% |
| multi 64 | 101.062 | 28.809 | 71.49% | 100.641 | 28.677 | 71.51% | 59.06% |
| nested 1 | 2.159 | 0.597 | 72.32% | 2.137 | 0.599 | 71.94% | 61.37% |
| nested 8 | 15.612 | 4.135 | 73.51% | 15.514 | 4.131 | 73.37% | 62.78% |
| nested 64 | 121.773 | 31.900 | 73.80% | 121.406 | 31.724 | 73.87% | 63.30% |
| missing 1 | 1.104 | 0.333 | 69.83% | 1.096 | 0.334 | 69.54% | 52.52% |
| missing 8 | 7.385 | 1.914 | 74.09% | 7.333 | 1.917 | 73.86% | 59.54% |
| missing 64 | 56.469 | 13.827 | 75.51% | 56.125 | 13.815 | 75.39% | 62.29% |
| fallback 1 | 1.509 | 0.645 | 57.25% | 1.485 | 0.639 | 56.96% | 41.16% |
| fallback 8 | 10.538 | 4.347 | 58.75% | 10.312 | 4.343 | 57.89% | 44.63% |
| fallback 64 | 81.465 | 33.303 | 59.12% | 79.988 | 33.230 | 58.46% | 44.88% |

All 30 cases took less time than pinned PHP in both modes. With 64 nested formats the pass saved 73.80% without preload and 73.87% with preload. Compared with the previous extension, all 27 tagged cases improved. The single untagged service took 0.15 ns longer. The untagged case never calls the new helper. These figures cover the pass alone.

## Factory builder cycles

[CheckFactoryBuilderCircularReferencePass](../src/Symfony/Component/DependencyInjection/Compiler/CheckFactoryBuilderCircularReferencePass.php) rejects a factory that would consume its builder before the builder was configured. For example, a builder can require an extension through a setter, while the extension needs the product in its constructor. A shared builder produces the path `product → builder → extension → product`. An inlined builder has no service ID, so its path is `product → extension → product`.

The [Rust traversal](src/dependency_injection/factory_builder_cycles.rs) starts from the builder's properties, method calls and configurator, in that order. A named reference follows aliases, skips missing, lazy and synthetic dependencies and visits only constructor arguments and the factory. An inline definition must be fully constructed, including its setup. Each product gets a separate set of visited IDs. Rust collects the successful branch while returning from recursion and excludes failed branches from the exception.

The [Zend adapter](src/zend_bridge.c) borrows fields from an exact builder and initialized definitions. The read stops at custom getters, observers, numeric product IDs that need a path, PHP references or unsupported values. Nested traversal uses a depth budget of 64 and a budget of 65,536 values per product. When Rust declines the graph, PHP resumes from the beginning before any callback has run. PHP owns the exception and the original cleanup in `finally`.

### Factory builder checks

The [seven additional tests](tests/FactoryBuilderCyclesTest.php) cover aliases, numeric paths, inlining, changes between products, custom getters, exceptions and deep arrays. The [integration check](integration/di-factory-builder-cycles.php) checks bounds, lazy objects and 4,096 releases after exceptions. Forcing the native helper to accept every graph broke five unchanged DI tests with and without preload.

In 16 local runs, 4,096 generated graphs agreed on paths, warnings and callbacks before and after each mutation. The runs included pinned PHP, this branch with and without the extension, and the extension with only this helper disabled. Both PHP builds ran with and without preload. The builder and eight generated containers produced identical values for all 72 factory products.

### Factory builder measurements

Run `python3 rust/tools/benchmark-json-controller.py --container-factory-builder-cycles --rounds 31 --iterations 4096` and repeat with `--preload-compiler`. The [benchmark](benchmarks/di-factory-builder-cycles.php) checks native selection before timing and verifies the exception count and path afterwards. Each batch runs the full pass on 1, 8 or 64 products. The last two groups contain a cycle on the final product, with a direct back edge or an intermediate service.

The table reports median microseconds per pass on macOS arm64 with PHP 8.5.6 and OPcache. Savings use Symfony `42c5c3beed` with the same preload policy. The last column uses the previous pass and extension at `ae79c91e9f` without preload.

| Case | PHP µs | Extension µs | Saved | Preloaded PHP µs | Preloaded extension µs | Saved with preload | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| plain 1 | 0.128 | 0.101 | 20.95% | 0.128 | 0.102 | 20.27% | 20.72% |
| plain 8 | 0.325 | 0.183 | 43.78% | 0.324 | 0.183 | 43.62% | 43.78% |
| plain 64 | 1.824 | 0.804 | 55.91% | 1.815 | 0.802 | 55.81% | 56.55% |
| static 1 | 0.139 | 0.103 | 25.94% | 0.138 | 0.102 | 25.76% | 25.73% |
| static 8 | 0.423 | 0.196 | 53.64% | 0.419 | 0.196 | 53.23% | 53.35% |
| static 64 | 2.658 | 0.905 | 65.96% | 2.604 | 0.904 | 65.29% | 65.20% |
| empty 1 | 0.345 | 0.129 | 62.55% | 0.344 | 0.129 | 62.51% | 61.76% |
| empty 8 | 2.070 | 0.405 | 80.42% | 2.066 | 0.405 | 80.42% | 79.68% |
| empty 64 | 15.699 | 2.583 | 83.54% | 15.770 | 2.582 | 83.63% | 82.87% |
| inline 1 | 0.916 | 0.203 | 77.83% | 0.909 | 0.203 | 77.67% | 77.60% |
| inline 8 | 6.496 | 0.997 | 84.65% | 6.465 | 0.995 | 84.60% | 84.42% |
| inline 64 | 50.719 | 7.693 | 84.83% | 50.720 | 7.546 | 85.12% | 84.73% |
| named 1 | 1.072 | 0.214 | 80.02% | 1.070 | 0.214 | 80.02% | 79.53% |
| named 8 | 7.826 | 1.084 | 86.15% | 7.820 | 1.084 | 86.14% | 85.78% |
| named 64 | 61.548 | 9.224 | 85.01% | 61.423 | 8.665 | 85.89% | 84.57% |
| alias 1 | 1.188 | 0.234 | 80.27% | 1.181 | 0.234 | 80.18% | 79.79% |
| alias 8 | 8.768 | 1.276 | 85.45% | 8.768 | 1.276 | 85.44% | 85.13% |
| alias 64 | 69.473 | 11.927 | 82.83% | 69.322 | 10.919 | 84.25% | 82.52% |
| nested 1 | 1.595 | 0.284 | 82.19% | 1.591 | 0.284 | 82.14% | 81.87% |
| nested 8 | 11.994 | 1.649 | 86.25% | 11.971 | 1.645 | 86.26% | 85.98% |
| nested 64 | 95.418 | 14.004 | 85.32% | 95.073 | 13.333 | 85.98% | 84.97% |
| lazy 1 | 0.835 | 0.209 | 75.02% | 0.835 | 0.209 | 74.95% | 74.44% |
| lazy 8 | 5.941 | 1.037 | 82.55% | 5.943 | 1.037 | 82.54% | 81.97% |
| lazy 64 | 46.805 | 8.875 | 81.04% | 46.673 | 8.290 | 82.24% | 80.18% |
| cycle 1 | 1.139 | 0.655 | 42.47% | 1.131 | 0.655 | 42.07% | 41.59% |
| cycle 8 | 7.937 | 1.513 | 80.94% | 7.931 | 1.513 | 80.92% | 80.52% |
| cycle 64 | 61.833 | 9.763 | 84.21% | 61.658 | 9.351 | 84.83% | 83.61% |
| indirect 1 | 1.403 | 0.749 | 46.62% | 1.404 | 0.746 | 46.87% | 45.60% |
| indirect 8 | 8.247 | 1.643 | 80.07% | 8.246 | 1.639 | 80.12% | 79.55% |
| indirect 64 | 62.253 | 10.107 | 83.76% | 61.951 | 9.499 | 84.67% | 83.35% |

All 30 cases had lower medians than pinned PHP in both modes. With 64 products using named builders, the pass took 85.01% less time without preload and 85.89% less with it. Compared with the preceding native build, 30 of the 30 medians improved. The figures cover this compiler pass alone.

## Callable services

[RegisterAsCallableAttributesPass](../src/Symfony/Component/DependencyInjection/Compiler/RegisterAsCallableAttributesPass.php) discovers methods marked with `#[AsCallable]`. [Rust](src/dependency_injection/callable_services.rs) can skip a dense snapshot when every definition is inactive. Once a service participates, PHP checks each subsequent definition as it reaches it. A tag callback can enable another service or make its own definition abstract.

The [Zend adapter](src/zend_bridge.c) reads linked user classes without autoloading the attribute or the service class. Rust selects public methods in declaration order, ignoring parameter attributes. PHP keeps one class's method names and direct tag data for the duration of the pass. Inherited and abstract methods still get fresh attribute instances and the original checks on `id` and `target`. Unresolved classes, custom reflectors, unknown attributes, repeated attributes, annotated constructors, destructors and non-public methods use reflection. The native scan accepts at most 65,536 method slots.

[RegisterCallableServicesPass](../src/Symfony/Component/DependencyInjection/Compiler/RegisterCallableServicesPass.php) consumes the tags. Rust keeps the last direct declaration for each method in its original position, then fills gaps with the first applicable inherited rule. The input must be a packed list of at most 4,096 tags. Numeric method keys, references and unexpected shapes return to PHP. PHP runs the attribute constructors and tag callbacks and creates each factory, alias and lazy service. Rust checks scalar tag values within 16 levels and 512 entries. PHP validates anything outside those bounds and reports the original error path for invalid values.

### Callable service checks

The [eight additional tests](tests/CallableServicesTest.php) also run against pinned PHP. They cover method casing, side effects, inherited rules, custom reflection, exceptions after partial registration and fresh attributes. The [integration check](integration/di-callable-services.php) checks autoload order with a class alias, early and late function binding and 4,096 object releases. Substituting wrong results for the inactivity check, method selection, declaration order and scalar validation affected 31, 31, 27 and 1 original DI tests respectively, with or without preload.

Each of 28 local runs matched the same 2,048 generated graphs on release and debug PHP, including tests with individual helpers disabled. Across eight containers the builder and dumped code agreed for all 72 consumers with and without preload.

### Callable service measurements

Run `python3 rust/tools/benchmark-json-controller.py --container-callable-services --rounds 31 --iterations 4096` and repeat with `--preload-compiler`. The [benchmark](benchmarks/di-callable-services.php) builds a fresh container for each batch of 1, 8 or 64 services. It checks service counts, tag consumption, factories, arguments and lazy flags outside the timer.

The first four groups measure discovery. The next three isolate registration with a fresh reflector, a cached reflector and a competing rule. The last five measure both passes together. The table reports median microseconds per batch on macOS arm64 with PHP 8.5.6 and OPcache. Each saving compares against Symfony `42c5c3beed` under the same preload policy. The last column compares against the two previous passes and extension at `5f2fb94641` without preload.

| Case | PHP µs | Extension µs | Saved | Preloaded PHP µs | Preloaded extension µs | Saved with preload | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| plain 1 | 0.099 | 0.085 | 14.14% | 0.099 | 0.086 | 13.42% | 13.73% |
| plain 8 | 0.267 | 0.112 | 57.95% | 0.265 | 0.113 | 57.38% | 57.44% |
| plain 64 | 1.476 | 0.335 | 77.32% | 1.471 | 0.335 | 77.20% | 77.55% |
| ignored 1 | 0.132 | 0.093 | 29.66% | 0.132 | 0.094 | 29.09% | 29.72% |
| ignored 8 | 0.474 | 0.202 | 57.32% | 0.476 | 0.205 | 57.05% | 56.97% |
| ignored 64 | 3.088 | 1.074 | 65.21% | 3.083 | 1.064 | 65.49% | 65.29% |
| unmarked 1 | 9.834 | 6.468 | 34.23% | 10.610 | 6.819 | 35.73% | 2.62% |
| unmarked 8 | 15.693 | 10.601 | 32.45% | 16.515 | 10.924 | 33.85% | 15.55% |
| unmarked 64 | 61.917 | 42.948 | 30.64% | 62.243 | 43.137 | 30.70% | 27.19% |
| scan 1 | 9.870 | 6.535 | 33.79% | 10.714 | 6.828 | 36.27% | 2.23% |
| scan 8 | 17.790 | 11.767 | 33.86% | 18.514 | 12.048 | 34.93% | 19.76% |
| scan 64 | 77.342 | 50.375 | 34.87% | 77.542 | 50.526 | 34.84% | 32.17% |
| register 1 | 12.563 | 9.033 | 28.10% | 13.332 | 9.407 | 29.44% | 2.22% |
| register 8 | 33.312 | 28.374 | 14.82% | 34.149 | 28.711 | 15.92% | 3.21% |
| register 64 | 197.485 | 179.313 | 9.20% | 197.133 | 179.130 | 9.13% | 3.04% |
| cached 1 | 3.470 | 3.223 | 7.11% | 3.394 | 3.169 | 6.62% | 2.22% |
| cached 8 | 24.173 | 22.349 | 7.55% | 24.016 | 22.292 | 7.18% | 3.52% |
| cached 64 | 187.581 | 173.247 | 7.64% | 186.658 | 172.792 | 7.43% | 3.20% |
| rules 1 | 12.442 | 9.130 | 26.62% | 13.352 | 9.434 | 29.34% | 1.32% |
| rules 8 | 33.547 | 28.816 | 14.10% | 34.350 | 29.128 | 15.20% | 2.09% |
| rules 64 | 198.107 | 181.320 | 8.47% | 198.304 | 182.272 | 8.08% | 2.35% |
| direct 1 | 13.668 | 10.282 | 24.77% | 14.520 | 10.603 | 26.98% | 1.54% |
| direct 8 | 42.229 | 34.517 | 18.26% | 43.076 | 34.869 | 19.05% | 9.35% |
| direct 64 | 264.402 | 223.048 | 15.64% | 264.590 | 223.540 | 15.51% | 12.00% |
| static 1 | 13.447 | 10.215 | 24.03% | 14.320 | 10.505 | 26.65% | 0.14% |
| static 8 | 40.839 | 34.125 | 16.44% | 41.588 | 34.456 | 17.15% | 7.20% |
| static 64 | 254.034 | 219.574 | 13.56% | 253.850 | 220.383 | 13.18% | 9.54% |
| nested 1 | 13.760 | 10.326 | 24.95% | 14.640 | 10.638 | 27.33% | 1.73% |
| nested 8 | 43.060 | 34.883 | 18.99% | 43.859 | 35.118 | 19.93% | 10.26% |
| nested 64 | 271.597 | 224.807 | 17.23% | 270.675 | 226.231 | 16.42% | 12.84% |
| inherited 1 | 14.059 | 11.026 | 21.57% | 14.980 | 11.335 | 24.33% | -1.68% |
| inherited 8 | 44.076 | 39.448 | 10.50% | 45.038 | 39.707 | 11.84% | 1.70% |
| inherited 64 | 277.714 | 258.718 | 6.84% | 278.169 | 258.663 | 7.01% | 2.74% |
| many 1 | 18.631 | 14.621 | 21.52% | 19.439 | 14.895 | 23.38% | 4.43% |
| many 8 | 80.075 | 66.412 | 17.06% | 80.642 | 66.835 | 17.12% | 11.64% |
| many 64 | 566.542 | 475.474 | 16.07% | 562.704 | 476.036 | 15.40% | 13.28% |

All 36 medians were lower than pinned Symfony under both policies. For 64 direct services, discovery and registration together took 15.64% less time without preload and 15.51% less with preload. Compared with the previous extension, 35 of the 36 medians improved. The largest relative increase was 1.68% for `inherited 1`, about 181 ns per batch. Two isolated trials on a single inherited method skipped reflection checks or used a class name filter without subclass matching. Neither recovered the previous median. The pass retains the original reflection checks for inherited methods. These measurements cover the compiler passes only.

## Tag decorators

[TagDecoratorPass](../src/Symfony/Component/DependencyInjection/Compiler/TagDecoratorPass.php) turns a resource tagged `container.tag_decorator` into one service definition per matching service ID. Each lookup sees the effects of earlier registrations. The [Zend adapter](src/zend_bridge.c) reads the requested tag and the exclusion marker together. It stops at a custom or lazy definition and lets PHP handle it. The [Rust selector](src/dependency_injection/tagged_services.rs) applies the resource and service rules.

The [Rust plan](src/dependency_injection/tag_decorators.rs) distinguishes a missing target, an ignored tag, a deep copy and multiple targets. An empty match with `NULL_ON_INVALID_REFERENCE` can still throw while serializing the definition. PHP constructs a single [DeepCloner](../src/Symfony/Component/VarExporter/DeepCloner.php) at the original point in the loop. This also preserves the defaults omitted by [Definition](../src/Symfony/Component/DependencyInjection/Definition.php) during serialization.

For multiple targets Rust checks the serialized form for a single plain definition. A scalar snapshot with ordinary arrays can be hydrated once. Each target receives a distinct PHP clone with copy-on-write arrays. The prototype stays local to that resource and is never handed to a builder. A later registration can mutate the source or the first copy without changing the remaining copies.

The scan stops after 16 array levels or 512 entries. Objects, references, unknown fields, alternate layouts, custom clone functions and active observers retain per-target hydration. The optimizer recognizes the native deepclone module and the Composer polyfill at `symfony/polyfill-deepclone/bootstrap81.php` on paths with forward slashes. Other layouts can still run the pass with separate hydration.

### Tag decorator checks

- Seven [additional tests](tests/TagDecoratorsTest.php) pass unchanged on pinned Symfony and both local backends. The [integration check](integration/di-tag-decorators.php) exercises namespace overrides, recursive inputs, oversized arrays and 4,096 object releases.
- PHP 8.5.6 and debug PHP 8.5.14 matched all 2,247 original DI cases, 4,974 assertions and ten optional skips. Making Rust skip every tag triggered two errors and six failures. Forcing all multiple targets to share a prototype escaped the original suite and failed two new tests covering object identity and PHP references.
- Each of 20 local runs matched 2,048 generated graphs including repeated tags, exclusions, callbacks, warnings and exceptions. Eight dumped containers matched 88 selected services with and without preload.

### Tag decorator measurements

Run `python3 rust/tools/benchmark-json-controller.py --container-tag-decorators --rounds 31 --iterations 4096` and repeat with `--preload-compiler`. The [benchmark](benchmarks/di-tag-decorators.php) builds fresh containers and checks order, metadata, removal and identity outside the timer. Cases with one target include one service plus the resource if present. The first pilot exposed the cost of checking the extension when no template was present. The final pass waits for a matching resource and reuses the order tag across its targets.

The table reports median microseconds per complete pass on macOS arm64 with PHP 8.5.6 and OPcache. Savings compare the extension with Symfony `42c5c3beed` under the same preload policy. The last column compares the current pass and extension with the previous pass and extension at `aa3abdb049` without preload. Negative savings mean more time.

| Case | PHP µs | Extension µs | Saved | Preloaded PHP µs | Preloaded extension µs | Saved with preload | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| plain 1 | 0.185 | 0.121 | 34.80% | 0.185 | 0.122 | 34.11% | -2.48% |
| plain 8 | 0.465 | 0.145 | 68.85% | 0.464 | 0.146 | 68.48% | 9.51% |
| plain 64 | 2.538 | 0.361 | 85.77% | 2.556 | 0.372 | 85.43% | 24.22% |
| ignored 1 | 0.737 | 0.416 | 43.50% | 0.746 | 0.413 | 44.66% | -4.58% |
| ignored 8 | 1.292 | 0.478 | 62.97% | 1.306 | 0.477 | 63.44% | 3.28% |
| ignored 64 | 5.481 | 0.935 | 82.94% | 5.497 | 0.944 | 82.83% | 17.93% |
| nullable 1 | 6.991 | 5.619 | 19.62% | 6.973 | 5.650 | 18.98% | -0.48% |
| nullable 8 | 6.267 | 4.388 | 29.99% | 6.286 | 4.397 | 30.05% | -0.26% |
| nullable 64 | 10.664 | 5.127 | 51.92% | 10.645 | 5.049 | 52.57% | 4.15% |
| scalar 1 | 7.640 | 6.270 | 17.93% | 7.656 | 6.192 | 19.12% | -0.66% |
| scalar 8 | 19.704 | 10.511 | 46.66% | 19.752 | 10.424 | 47.22% | 39.84% |
| scalar 64 | 113.137 | 39.639 | 64.96% | 113.438 | 39.498 | 65.18% | 62.24% |
| ordered 1 | 9.132 | 7.752 | 15.10% | 9.111 | 7.663 | 15.90% | -0.56% |
| ordered 8 | 22.002 | 11.991 | 45.50% | 22.061 | 11.897 | 46.07% | 39.72% |
| ordered 64 | 121.486 | 40.683 | 66.51% | 122.149 | 40.547 | 66.81% | 64.06% |
| repeated 1 | 10.279 | 8.886 | 13.55% | 10.349 | 8.768 | 15.28% | -1.20% |
| repeated 8 | 34.803 | 16.266 | 53.26% | 34.926 | 16.121 | 53.84% | 48.87% |
| repeated 64 | 226.617 | 78.734 | 65.26% | 227.403 | 78.392 | 65.53% | 62.77% |
| nested 1 | 11.878 | 9.483 | 20.17% | 11.921 | 9.432 | 20.88% | 0.02% |
| nested 8 | 29.360 | 26.204 | 10.75% | 29.441 | 26.149 | 11.18% | -0.69% |
| nested 64 | 164.754 | 155.171 | 5.82% | 166.085 | 155.533 | 6.35% | -0.35% |
| reference 1 | 10.457 | 9.003 | 13.91% | 10.408 | 8.931 | 14.19% | -1.00% |
| reference 8 | 28.807 | 26.558 | 7.81% | 28.881 | 26.483 | 8.31% | -0.34% |
| reference 64 | 170.815 | 163.171 | 4.48% | 171.876 | 162.413 | 5.51% | -0.05% |

All 24 cases had lower medians than pinned Symfony under both policies. Against the previous native build 12 cases improved and 12 took more time. For 64 scalar, ordered and repeated targets, snapshot reuse cut the median by 62.24%, 64.06% and 62.77% respectively. The largest relative increase was 4.58% for one ignored target, about 18 ns. The largest absolute increase was 0.54 µs for 64 nested services. These cases still need separate hydration or have no repeated work to amortize the checks.

The existing [tag lookup benchmark](benchmarks/di-tagged-services.php) ran separately with `--container-tagged-services --rounds 31 --iterations 16384`. Its 14 cases took 37.68% to 85.49% less time than pinned PHP.

## Decorator attributes and Composer discovery

[AutowireAsDecoratorPass](../src/Symfony/Component/DependencyInjection/Compiler/AutowireAsDecoratorPass.php) handles both `#[AsDecorator]` and `#[AsTagDecorator]`. The [Rust selector](src/dependency_injection/decorator_attributes.rs) checks each definition just before it is visited. Callbacks can enable the next service. A service needs autowiring and must lack `container.ignore_attributes`. Abstract and excluded definitions can still participate.

Symfony still resolves the class and tracks its resources for each service. Once both filter classes are loaded, Rust recognizes up to 16 direct decorator attributes. It identifies empty lists, ordinary decorators, tag decorators and the tag position in a mixed list. PHP takes a single reflection snapshot for a known group. It applies service decorators in declaration order before the tag. A one-entry cache shares reflection metadata during the pass, with fresh attribute instances and clones for each service. Unknown names, inherited attribute types, repeated tags, longer lists and custom reflectors take the two original filtered lookups.

Rust builds the `within` and `around` lists after PHP binds the namespace function. Both `"0"` and an empty string become one-element lists. Existing arrays retain keys and references. PHP clears earlier constraints only when a new list is present. It preserves the distinction between an explicit priority and a priority decided by constraints, adds aliases and handles service registration and removal.

### Composer resource discovery

The first reflection lookup in a container can trigger [ComposerResource](../src/Symfony/Component/Config/Resource/ComposerResource.php). It asks PHP for the current declared classes on each refresh. [Rust](src/config.rs) selects names starting with the exact bytes `ComposerAutoloaderInit` in declaration order. It keeps no cross-call class list. PHP still binds the original prefix check and reads each installation path and timestamp. Namespace overrides, observer hooks, unexpected data and lists without matches retain the original scan.

### Decorator attribute checks

- The seven [additional tests](tests/DecoratorAttributesTest.php) pass on pinned Symfony and both local backends. They exercise mixed order, collisions, callbacks, custom reflection, lazy initialization and partial state when a repeated tag fails.
- The [integration check](integration/di-decorator-attributes.php) covers filter autoloading, early and late overrides, direct native results and the release of nested objects after 4,096 plans.
- PHP 8.5.6 and debug PHP 8.5.14 matched the 2,247 DI cases with 4,974 assertions and ten skips and the 783 Config cases with 1,396 assertions and no skips. Returning no eligible definitions or no attributes caused eight DI errors or failures each. Empty constraints caused five failures. Returning no Composer initializers caused one Config failure.
- Local comparisons matched 2,048 generated graphs per mode and all 33 decorated services from six dumped containers. Adding three vendor directories, changing an installation timestamp, deleting a manifest and creating an alias preserved vendor order and freshness.
- Inline service resolution now checks explicit arguments with `instanceof AutowireInline` on both paths before reading the value. Targeted Psalm analysis of the three changed Symfony files reported no errors.

### Decorator attribute measurements

Run `python3 rust/tools/benchmark-json-controller.py --container-decorator-attributes --rounds 31 --iterations 4096` and repeat with `--preload-compiler`. The [benchmark](benchmarks/di-decorator-attributes.php) times the complete pass on fresh containers with one, eight or 64 input definitions. Setup and checks of identities, decorated services, tags, aliases and order run outside the timer. The pilot exposed a regression for ordered and mixed lists. Filtering the live Composer class list, reusing the last known reflection metadata and splitting mixed attributes in one lookup reduced that cost.

Both strict runs measured lower medians in all 24 cases. Times are microseconds on macOS arm64 with PHP 8.5.6 and OPcache. Savings compare with Symfony `42c5c3beed` under the same preload policy. The last column compares with the two previous PHP files at `c33fc20a9d` using the same extension without preload.

| Case | PHP µs | Extension µs | Saved | Preloaded PHP µs | Preloaded extension µs | Saved with preload | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| plain 1 | 0.204 | 0.114 | 43.94% | 0.203 | 0.112 | 44.77% | 43.68% |
| plain 8 | 0.749 | 0.325 | 56.60% | 0.742 | 0.318 | 57.06% | 56.74% |
| plain 64 | 4.859 | 1.842 | 62.09% | 4.854 | 1.826 | 62.37% | 62.15% |
| ignored 1 | 0.188 | 0.126 | 33.00% | 0.186 | 0.124 | 33.30% | 33.73% |
| ignored 8 | 0.632 | 0.416 | 34.21% | 0.623 | 0.413 | 33.74% | 33.71% |
| ignored 64 | 3.926 | 2.635 | 32.90% | 3.887 | 2.607 | 32.93% | 33.40% |
| autowired 1 | 10.196 | 6.718 | 34.12% | 10.891 | 6.965 | 36.05% | 34.24% |
| autowired 8 | 15.482 | 11.171 | 27.85% | 16.286 | 11.302 | 30.60% | 28.76% |
| autowired 64 | 57.999 | 45.916 | 20.83% | 58.364 | 45.305 | 22.37% | 21.24% |
| single 1 | 10.604 | 7.204 | 32.06% | 11.229 | 7.403 | 34.07% | 32.41% |
| single 8 | 19.546 | 15.073 | 22.89% | 20.140 | 15.060 | 25.22% | 23.60% |
| single 64 | 87.679 | 74.826 | 14.66% | 87.640 | 73.152 | 16.53% | 15.76% |
| ordered 1 | 10.906 | 7.515 | 31.10% | 11.463 | 7.731 | 32.56% | 31.39% |
| ordered 8 | 21.592 | 16.926 | 21.61% | 21.964 | 17.037 | 22.43% | 20.63% |
| ordered 64 | 101.109 | 88.395 | 12.57% | 100.221 | 87.186 | 13.01% | 12.51% |
| multiple 1 | 12.064 | 8.871 | 26.47% | 12.875 | 8.992 | 30.16% | 28.13% |
| multiple 8 | 30.515 | 25.746 | 15.63% | 31.123 | 25.845 | 16.96% | 15.42% |
| multiple 64 | 172.892 | 156.814 | 9.30% | 172.325 | 155.510 | 9.76% | 8.92% |
| tagged 1 | 11.280 | 8.134 | 27.89% | 12.132 | 8.296 | 31.62% | 29.41% |
| tagged 8 | 24.381 | 20.054 | 17.75% | 25.129 | 20.212 | 19.57% | 17.45% |
| tagged 64 | 124.902 | 110.839 | 11.26% | 124.399 | 110.525 | 11.15% | 10.43% |
| mixed 1 | 12.291 | 9.113 | 25.85% | 13.175 | 9.283 | 29.54% | 26.87% |
| mixed 8 | 31.794 | 27.064 | 14.88% | 32.377 | 27.074 | 16.38% | 15.40% |
| mixed 64 | 183.914 | 165.777 | 9.86% | 182.571 | 164.497 | 9.90% | 8.76% |

A separate 21-round local comparison kept the previous Composer resource in both runs, populated reflection metadata before timing and used 2,048 iterations. For 64 services the decorator pass alone took 9.50% less time for ordered decorators and 7.76% less for mixed decorators. All 24 warm comparisons had lower medians. The smallest difference was 1.38% for one mixed definition.

## Inline service attributes

[ResolveAutowireInlineAttributesPass](../src/Symfony/Component/DependencyInjection/Compiler/ResolveAutowireInlineAttributesPass.php) creates a private service for each applicable `#[AutowireInline]` parameter. The [Rust implementation](src/dependency_injection/autowire_inline.rs) skips ordinary definition trees that have no work and resumes after each PHP visit. It reads later definitions again because an attribute callback can change them. An excluded root skips the entire tree. An ignored definition still visits its children. An abstract definition can declare inline services.

For a user method with up to 64 fixed parameters, Rust selects the parameter positions that need PHP. A named argument takes precedence over the positional value, including a child definition's `index_N` override. An empty positional string allows reflection. A named empty string or an explicit null suppresses it. An explicit attribute stays in the original array and the native plan contains only the key. A null entry asks PHP to inspect the parameter's attributes. When the plan is empty, Symfony can skip both the reflection objects for the parameters and the temporary resolver container.

PHP handles the first autoload of the attribute filter, unrelated attribute classes, attribute construction, type export, parameter substitution, service IDs and nested registration. Referenced inputs, variadic or internal methods, function factories, longer signatures, custom passes, custom builders and observable namespace overrides keep the ordinary PHP parameter loop. PHP also handles a missing Config resource interface so that constructing a temporary builder still triggers the expected autoload.

### Inline service checks

- The eight [additional tests](tests/AutowireInlineTest.php) pass against pinned Symfony and both local modes. They check named and child overrides, abstract and ignored definitions, callbacks, nested service IDs, setters, variadic arguments and type handling.
- The [integration check](integration/di-autowire-inline.php) covers the first filter lookup, early and late namespace overrides, offsets and 4,096 successive plans. Weak references verify that no explicit attribute survives through the returned keys.
- PHP 8.5.6 and debug PHP 8.5.14 matched the 2,247 DI cases, 4,974 assertions and ten skips with and without preload. Forcing either an empty argument plan or a completed walk in isolation caused one error and two failures in the unchanged suite.
- Local checks against the pinned revision matched 2,048 generated graphs per mode, including warnings, exceptions, partial state, service IDs and argument order. Six compiled and reloaded containers matched all 21 services. Signatures of 1, 32, 63, 64, 65 and 129 parameters exercised both sides of the mask limit.

### Inline service measurements

Run `python3 rust/tools/benchmark-json-controller.py --container-autowire-inline --rounds 31 --iterations 4096` and repeat with `--preload-compiler`. The [benchmark](benchmarks/di-autowire-inline.php) times the complete pass on fresh containers in a reused process. It verifies argument arrays, method calls, generated references and service classes outside the timer. The number in each row counts input services. The nested case produces two additional definitions per input.

Both strict comparisons measured lower medians for all 24 cases on PHP 8.5.6 with OPcache on macOS arm64. Times cover this pass only. Savings compare with Symfony `42c5c3beed` using the same preload policy. The last column compares the two PHP pass files with their versions at `4c3edde1c3` using the same extension without preload.

| Case | PHP µs | Extension µs | Saved | Preloaded PHP µs | Preloaded extension µs | Saved with preload | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| plain 1 | 1.325 | 0.362 | 72.67% | 1.321 | 0.364 | 72.44% | 74.05% |
| plain 8 | 5.280 | 0.683 | 87.07% | 5.273 | 0.689 | 86.93% | 87.60% |
| plain 64 | 36.619 | 3.120 | 91.48% | 36.241 | 3.119 | 91.39% | 91.68% |
| autowired 1 | 12.671 | 10.786 | 14.88% | 13.395 | 11.709 | 12.59% | 15.41% |
| autowired 8 | 30.595 | 20.055 | 34.45% | 31.609 | 20.981 | 33.62% | 35.01% |
| autowired 64 | 174.399 | 93.253 | 46.53% | 177.112 | 94.383 | 46.71% | 46.97% |
| supplied 1 | 12.323 | 10.683 | 13.31% | 13.087 | 11.703 | 10.57% | 13.47% |
| supplied 8 | 30.572 | 20.877 | 31.71% | 31.610 | 21.882 | 30.77% | 32.07% |
| supplied 64 | 174.401 | 98.823 | 43.34% | 177.075 | 100.247 | 43.39% | 43.97% |
| named 1 | 12.386 | 10.685 | 13.73% | 13.192 | 11.707 | 11.25% | 13.85% |
| named 8 | 31.254 | 21.020 | 32.74% | 32.271 | 22.035 | 31.72% | 33.19% |
| named 64 | 179.839 | 99.826 | 44.49% | 182.486 | 101.125 | 44.58% | 45.00% |
| setters 1 | 14.508 | 11.830 | 18.46% | 15.409 | 12.841 | 16.66% | 18.62% |
| setters 8 | 47.256 | 28.539 | 39.61% | 48.290 | 29.514 | 38.88% | 38.92% |
| setters 64 | 306.590 | 158.422 | 48.33% | 309.764 | 159.329 | 48.56% | 47.54% |
| annotated 1 | 20.813 | 18.492 | 11.15% | 21.586 | 19.428 | 10.00% | 4.90% |
| annotated 8 | 81.520 | 64.677 | 20.66% | 83.015 | 65.631 | 20.94% | 7.59% |
| annotated 64 | 569.972 | 436.961 | 23.34% | 576.482 | 437.175 | 24.17% | 8.73% |
| child 1 | 20.469 | 18.534 | 9.46% | 21.342 | 19.645 | 7.95% | 2.85% |
| child 8 | 87.929 | 74.540 | 15.23% | 89.652 | 75.302 | 16.01% | 2.57% |
| child 64 | 620.025 | 514.306 | 17.05% | 628.576 | 513.363 | 18.33% | 2.25% |
| nested 1 | 27.497 | 23.569 | 14.28% | 28.402 | 24.545 | 13.58% | 4.26% |
| nested 8 | 142.477 | 112.305 | 21.18% | 143.782 | 112.730 | 21.60% | 5.53% |
| nested 64 | 1052.072 | 814.710 | 22.56% | 1060.003 | 811.221 | 23.47% | 5.40% |

## Decorator stack resolution

[ResolveDecoratorStackPass](../src/Symfony/Component/DependencyInjection/Compiler/ResolveDecoratorStackPass.php) collects stack arguments and resolves their service names before the general decorator pass runs. The [Rust implementation](src/dependency_injection/decorator_stacks.rs) scans ordinary definitions in insertion order. It skips empty tag maps and leaves the complete scan to PHP if a custom definition, malformed stack or tag decorator needs PHP callbacks.

The planner visits one root at a time. An inline definition keeps its identity. A reference or alias contributes the nested service name that PHP uses as the parent of a new child definition. For example, layer `outer.first` referencing layer `inner.2` produces `.outer.first.inner.2` with parent `.inner.2`. Numeric indexes use signed decimal notation. The active path compares exact bytes, so `01` and `1` remain distinct. When a service occurs twice on that path, PHP receives only the loop and throws its usual exception.

PHP binds the original search functions on the first root and `array_pop()` on the first completed reference. Each group of functions is checked once. Subsequent eligible roots can use Rust. PHP still handles custom accessors, lazy objects, cloning a child that extends a stack, duplicate expanded keys and sparse layer arrays. A path exceeding 64 levels or a root requiring more than 65,536 visits also returns to PHP. The native planner applies no service mutations. PHP sets the parents, decoration priorities, order constraints, visibility and deprecation metadata.

### Decorator stack checks

- The ten [additional tests](tests/DecoratorStacksTest.php) pass against pinned Symfony too. They cover repeated references, mixed keys, identity, child overrides, cycle paths, callbacks, collisions, lazy initialization and partial state on failure.
- The [integration check](integration/di-decorator-stacks.php) tests namespace overrides before and after binding, byte-preserving keys, the recursion limit and 4,096 successive plans. Weak references verify that earlier decorators are released.
- PHP 8.5.6 and debug PHP 8.5.14 matched the 2,247 DI cases, 4,974 assertions and ten skips with and without preload. A temporary empty collector caused ten errors and seven failures in the unchanged suite. Returning a spurious cycle from the planner caused 14 errors and one failure.
- A local comparison of 2,048 generated graphs per mode matched pinned PHP for definition order, object reuse, aliases, callbacks, properties, errors and cleanup. A separate check compiled the six existing PHP and YAML stack fixtures and loaded the dumped containers. All 14 selected services matched the original containers with and without preloading.

### Decorator stack measurements

Run `python3 rust/tools/benchmark-json-controller.py --container-decorator-stacks --rounds 31 --iterations 4096` and repeat with `--preload-compiler`. The [benchmark](benchmarks/di-decorator-stacks.php) times the entire pass on fresh containers in a reused process. Setup and verification run outside the timer. It checks aliases, parent IDs and inline object identity. Plain and tagged groups measure discovery when no decorator stack exists. The remaining groups vary stack width or chain depth.

The initial implementation spent more time on a single inline layer than PHP. Remembering when each namespaced function was bound removed repeated lookups from the hot path. Both strict runs measured lower medians for all 18 cases. These timings cover the pass alone. They do not measure application startup.

Medians in microseconds use PHP 8.5.6 and OPcache on macOS arm64. Savings compare against Symfony `42c5c3beed` with the same preload policy. The last column compares against this pass at `e480ceba4e` with the same extension loaded.

| Case | PHP µs | Extension µs | Saved | Preloaded PHP µs | Preloaded extension µs | Saved with preload | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| plain 4 | 0.278 | 0.132 | 52.62% | 0.269 | 0.128 | 52.53% | 52.85% |
| plain 64 | 2.533 | 0.260 | 89.72% | 2.439 | 0.257 | 89.46% | 89.45% |
| plain 512 | 18.802 | 1.734 | 90.78% | 18.198 | 1.662 | 90.87% | 90.58% |
| tags 4 | 0.283 | 0.146 | 48.53% | 0.274 | 0.144 | 47.47% | 48.06% |
| tags 64 | 2.585 | 0.725 | 71.94% | 2.476 | 0.689 | 72.16% | 72.23% |
| tags 512 | 19.286 | 5.203 | 73.02% | 18.495 | 5.005 | 72.94% | 73.00% |
| flat 1 | 1.662 | 1.551 | 6.69% | 1.619 | 1.530 | 5.49% | 6.87% |
| flat 8 | 4.400 | 4.063 | 7.66% | 4.246 | 3.944 | 7.11% | 7.56% |
| flat 64 | 25.951 | 24.581 | 5.28% | 25.585 | 23.542 | 7.99% | 8.40% |
| references 1 | 2.018 | 1.663 | 17.57% | 1.993 | 1.626 | 18.39% | 18.02% |
| references 8 | 7.465 | 5.067 | 32.13% | 7.163 | 4.959 | 30.78% | 31.70% |
| references 64 | 50.514 | 32.238 | 36.18% | 48.417 | 31.056 | 35.86% | 35.70% |
| nested 1 | 4.316 | 3.886 | 9.97% | 4.236 | 3.840 | 9.35% | 10.13% |
| nested 8 | 13.623 | 10.815 | 20.61% | 13.125 | 10.643 | 18.91% | 20.41% |
| nested 64 | 85.732 | 65.712 | 23.35% | 83.779 | 63.509 | 24.19% | 23.81% |
| chain 2 | 4.141 | 3.027 | 26.91% | 4.021 | 2.966 | 26.24% | 26.73% |
| chain 8 | 27.314 | 12.417 | 54.54% | 26.310 | 12.133 | 53.88% | 54.33% |
| chain 32 | 347.752 | 96.913 | 72.13% | 336.025 | 93.526 | 72.17% | 72.26% |

## Configuration placeholder values

[ValidateEnvPlaceholdersPass](../src/Symfony/Component/DependencyInjection/Compiler/ValidateEnvPlaceholdersPass.php) gives the Config component example values for each placeholder. The [native implementation](src/dependency_injection/placeholder_values.rs) reads only parameter defaults and processor type declarations. It never reads environment variables.

For `default:a:default:b:int:COUNT`, Rust visits `a`, then `b`, then the types declared for `int`. A later value of the same type replaces the earlier one in its original position. A missing raw default produces an empty string. An explicit null stays null under the string key.

PHP resolves the original namespaced calls on first use. The pass remembers which calls have run and checks their bindings before allowing Rust to handle that path. The first nonempty parameter bag also runs the PHP constructor. Later calls can reuse the parameter array when all keys and values are safe to copy without conversions. Possible numeric names, references and objects still go through the constructor.

Rust builds a batch for the supported entries and reuses the last plain processor row within that call. Zend separates shared arrays on write. PHP handles unbound paths, enum defaults, sparse or mutable declarations and numeric type keys. It still registers each placeholder in order, processes the extension configuration, names unused placeholders and clears them on success.

### Configuration placeholder checks

- The eight [additional tests](tests/PlaceholderValuesTest.php) pass on the pinned sources too. They cover nested defaults, collisions, nulls, enums, numeric keys, unused groups, exceptions and callbacks that change later values.
- The [integration check](integration/di-placeholder-values.php) exercises early and late function overrides, 8,192 nested defaults and 4,096 changes of input with copy-on-write checks.
- The 2,247 DI cases matched with 4,974 assertions and ten skips on PHP 8.5.6 and debug PHP 8.5.14, including both preload configurations. Returning empty rows from a temporary replacement for the native helper produced 17 errors and six failures in the unchanged suite.
- A local differential check compared 2,048 generated configurations per mode against pinned PHP. Values, callback order, exceptions and cleanup matched across PHP, Rust and Rust with the batch helper disabled. The comparison normalized the path and line of the PHP call to `ParameterBag::set()` in type errors.

### Configuration placeholder measurements

Run `python3 rust/tools/benchmark-json-controller.py --container-placeholder-values --rounds 31 --iterations 4096` and repeat with `--preload-compiler`. The [benchmark](benchmarks/di-placeholder-values.php) creates a real container, registers an extension and prepares the placeholders before timing. Each iteration times the pass and checks the complete placeholder map outside the timer. Mixed groups begin with an explicit null. The numbers describe repeated validation in one process. They do not measure a full container build or a request.

An initial batch implementation spent more time checking bindings and rebuilding the parameter bag than it saved for one simple placeholder. Remembering resolved calls and reusing ordinary parameter snapshots removed that regression. Repeated processor prefixes also share one row until a PHP write separates them.

Both strict comparisons passed all 15 cases on macOS arm64 with PHP 8.5.6 and OPcache. The table gives median microseconds per pass. Savings compare to Symfony `42c5c3beed` under the same preload policy. The last column compares to the previous pass at `020d4b90d5` with the same extension loaded.

| Case | PHP µs | Extension µs | Saved | Preloaded PHP µs | Preloaded extension µs | Saved with preload | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| raw 1 | 0.824 | 0.673 | 18.41% | 0.812 | 0.665 | 18.05% | 18.12% |
| raw 16 | 4.659 | 2.742 | 41.15% | 4.665 | 2.729 | 41.50% | 41.33% |
| raw 256 | 66.805 | 38.299 | 42.67% | 66.299 | 37.885 | 42.86% | 42.73% |
| typed 1 | 0.786 | 0.656 | 16.49% | 0.777 | 0.647 | 16.65% | 16.68% |
| typed 16 | 4.602 | 2.244 | 51.23% | 4.598 | 2.236 | 51.36% | 51.34% |
| typed 256 | 66.719 | 29.005 | 56.53% | 66.891 | 28.490 | 57.41% | 57.07% |
| default 1 | 1.179 | 0.674 | 42.82% | 1.172 | 0.666 | 43.19% | 43.43% |
| default 16 | 10.369 | 3.149 | 69.63% | 10.352 | 3.140 | 69.67% | 69.77% |
| default 256 | 156.435 | 43.622 | 72.11% | 156.273 | 43.312 | 72.28% | 72.13% |
| nested 1 | 2.204 | 0.734 | 66.72% | 2.191 | 0.726 | 66.88% | 66.78% |
| nested 16 | 26.922 | 4.991 | 81.46% | 26.837 | 4.953 | 81.54% | 81.56% |
| nested 256 | 415.123 | 73.161 | 82.38% | 415.638 | 72.987 | 82.44% | 82.54% |
| mixed 1 | 0.899 | 0.653 | 27.30% | 0.893 | 0.640 | 28.35% | 27.87% |
| mixed 16 | 12.287 | 3.555 | 71.07% | 12.189 | 3.525 | 71.08% | 71.15% |
| mixed 256 | 184.299 | 47.979 | 73.97% | 183.206 | 47.500 | 74.07% | 74.17% |

## Processor type registration

[RegisterEnvVarProcessorsPass](../src/Symfony/Component/DependencyInjection/Compiler/RegisterEnvVarProcessorsPass.php) registers the types that each processor declares for its prefixes. It can build a service locator without reading any environment values. Application processors run in their original order. The last processor declaring a prefix wins, and the built-in defaults fill only missing entries.

PHP creates the first reference and validates the first declaration before delegating a group. This preserves when the compiler namespace resolves `explode()`. The [Rust parser](src/dependency_injection/processor_types.rs) checks the declarations against Symfony's allowed type names, preserving order, duplicate tokens and integer keys. It shares up to eight lists for repeated declarations within a call. PHP separates those lists on write. Nothing survives the call in Rust.

The PHP loop takes over for a conversion, a reference, a namespace override, a sparse table or an invalid token. That loop reports the first error and keeps any earlier processor callbacks observable. Later type conversions cannot run ahead of an exception.

### Processor type checks

- Eight [additional tests](tests/ProcessorTypesTest.php) also pass on the pinned sources. They cover prefix conflicts, numeric keys, empty declarations, unions, mutable inputs, bag overrides, failed registrations and reuse.
- The [integration check](integration/di-processor-types.php) covers the native entry point, early and late namespace overrides, and 4,096 changes of prefix and type per run. A weak reference checks that each builder is released. Replacing the helper with an empty map in an isolated process caused three errors and four failures in the unchanged DI tests, with and without preload.
- The DI suite matched all 2,247 tests, 4,974 assertions and ten skips on PHP 8.5.6 and debug PHP 8.5.14. A local comparison of 2,048 generated configurations per mode matched the pinned maps, aliases, exceptions and callback counts with PHP, the extension and the helper disabled. Both ordinary and preloaded runs agreed.

### Preloading the compiler

Long-lived workers that compile containers can load the standard passes during OPcache startup. Include [di-compiler.php](preload/di-compiler.php) from the worker's preload script after registering the application's Composer autoloader. The helper constructs a fresh builder and requests its default pass configuration. No application services are compiled or retained. Preloading moves the class loading cost to worker startup and keeps those classes resident. A worker that only uses generated containers may never need these passes.

The helper is optional. It changes no PHP configuration by itself. Four additional runs of the complete DI suite matched with the standard passes preloaded. The benchmark verifies the classes are present before first use and checks their source paths.

### Processor type measurements

Run `python3 rust/tools/benchmark-json-controller.py --container-processor-types --rounds 31 --iterations 4096` and repeat with `--preload-compiler`. Both runs archive DI and Config with the pinned commit's timestamps for resource freshness checks. The [fixture](benchmarks/di-processor-types.php) times the pass on a plain parameter bag, defaults, a single custom prefix, overrides, all built-in declarations, an invalid union and groups of scalar or union types. It checks exact type maps and locator registration.

The last five rows time complete compilation. The first compile includes the first use of the standard pass configuration in the process. Repeated compile measures subsequent builds of fresh containers without custom processors. Compile 0 combines both. Compile 4 and 64 use one processor with the indicated number of custom prefixes. OPcache startup occurs before these timers.

The Rust parser reuses repeated type lists after an initial experiment allocated one per prefix. An early return for plain bags reduced the extra time against the previous pass from about 10 ns to 1 ns. Rechecking small groups before allocation added work on valid inputs and barely changed the invalid case, so the final parser validates as it builds the group.

Both strict comparisons flagged two rows out of 17. Reporting an invalid union took 1.96% longer without preload and 1.39% longer with preload. PHP repeats validation on this path to preserve the exception. First compilation without preload took 14.007 ms versus 12.439 ms on pinned PHP. Using equivalent component loaders in a separate experiment reduced the gap but did not close it. The previous pass with the extension took 14.066 ms in the separate comparison. With preload the first compilation took 1.667 ms versus 1.643 ms. The extension won 15 of the 31 pairs, so this sample does not establish an advantage. Repeated compilation saved 27.70% without preload and 28.33% with preload. The performance gate stays open.

Medians below use PHP 8.5.6 with OPcache on macOS arm64. Savings compare the extension with Symfony `42c5c3beed` under the same preload policy. The last column compares the pass with `392ef60a06` in a separate 31-round run using the same extension without preload. Negative values indicate a longer duration.

| Case | PHP µs | Extension µs | Saved | Preloaded PHP µs | Preloaded extension µs | Saved with preload | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| plain | 0.177 | 0.148 | 16.51% | 0.169 | 0.140 | 17.35% | -0.88% |
| defaults | 2.304 | 1.066 | 53.76% | 2.309 | 1.058 | 54.18% | 53.42% |
| single | 20.821 | 19.031 | 8.60% | 19.441 | 17.110 | 11.99% | 6.00% |
| override | 16.959 | 14.770 | 12.91% | 17.810 | 15.617 | 12.31% | 5.55% |
| builtins | 27.283 | 23.559 | 13.65% | 28.053 | 24.367 | 13.14% | 3.69% |
| invalid | 10.957 | 11.171 | -1.96% | 11.858 | 12.023 | -1.39% | -2.43% |
| scalar 4 | 17.909 | 15.296 | 14.59% | 18.722 | 16.080 | 14.12% | 7.47% |
| scalar 64 | 56.840 | 47.411 | 16.59% | 56.961 | 47.630 | 16.38% | 5.94% |
| scalar 256 | 182.236 | 150.442 | 17.45% | 179.697 | 149.911 | 16.58% | 5.92% |
| union 4 | 18.353 | 15.547 | 15.29% | 19.324 | 16.301 | 15.64% | 8.86% |
| union 64 | 62.785 | 47.504 | 24.34% | 62.685 | 47.886 | 23.61% | 15.16% |
| union 256 | 204.022 | 150.953 | 26.01% | 200.189 | 148.903 | 25.62% | 18.65% |
| first compile | 12439.208 | 14006.833 | -12.60% | 1643.208 | 1666.625 | -1.43% | 0.39% |
| repeated compile | 580.831 | 419.947 | 27.70% | 585.100 | 419.356 | 28.33% | 0.32% |
| compile 0 | 1322.680 | 1272.547 | 3.79% | 652.688 | 497.310 | 23.81% | 0.43% |
| compile 4 | 744.570 | 565.586 | 24.04% | 750.862 | 569.489 | 24.16% | -0.22% |
| compile 64 | 1627.164 | 1329.469 | 18.30% | 1639.182 | 1330.050 | 18.86% | 0.75% |

## Missing dependencies

[RemoveMissingDependenciesPass](../src/Symfony/Component/DependencyInjection/Compiler/RemoveMissingDependenciesPass.php) reads `container.remove_if_missing` tags. Symfony must validate all attributes before it removes any services. PHP checks the first tag to bind the namespace functions. For an ordinary builder and the built-in functions, [Rust](src/dependency_injection/missing_dependencies.rs) checks the snapshot and finds the first unmet service condition. Invalid or unsupported tags go through the original validation in declaration order.

Rust checks alternatives in order and follows ordinary aliases to their definitions. A class or package condition, a custom alias conversion or a value requiring PHP coercion returns control to PHP. Each subsequent step reads the live maps again. The pass repeats the sweep after a removal because an earlier service can depend on a later one.

PHP issues the diagnostic for the first failing tag and recursively removes aliases. Each level has its own snapshot. Rust finds the next matching alias or PHP callback. PHP holds the last target through removal of its parent, preserving what a destructor can observe.

### Missing dependency checks

- Ten [additional tests](tests/MissingDependenciesTest.php) pass on the pinned PHP sources and with the extension. The [integration check](integration/di-missing-dependencies.php) exercises the native functions, namespace overrides and 4,096 cycles of removal and re-registration.
- In isolated negative controls, forcing the service scan to keep everything caused nine failures in the unchanged DI suite. Skipping the alias scan caused two failures. Both results repeated with preloading. Releasing the final alias too soon in a temporary copy failed only the new destructor test.
- PHP 8.5.6 and debug PHP 8.5.14 matched the 2,247 upstream cases, 4,974 assertions and ten skips with and without preload. A local comparison of 2,048 service graphs per configuration covered changing definitions during logging, cycles, numeric IDs and custom conversions. The PHP fallback, the extension and each run with one helper disabled matched the pinned errors, remaining IDs, removals, logs and conversion counts. Weak references confirmed that the builders were released.

### Missing dependency measurements

Run the [benchmark](tools/benchmark-json-controller.py) with `--container-missing-dependencies --rounds 31 --iterations 4096`. The [fixture](benchmarks/di-missing-dependencies.php) prepares the builder outside the timer. Plain has no tags. Present, alternatives and class keep all services. Mixed uses a class check every eighth service. Missing removes every tagged service. Forward and reverse put a dependency chain in opposite orders. Alias follows a growing chain and tree removes two levels of aliases per service. The last three rows time full compilation with half the tagged services missing a dependency.

An early version increased the time for small builders without tags and for four class checks. Returning before creating the traversal state and using the original PHP loop for class-only sweeps reduced both costs. All 30 pass medians improved over the previous implementation. Compiling four tagged services took 505.486 µs versus 505.433 µs previously. This 0.01% difference is smaller than the median absolute deviation of either run (9.202 and 4.977 µs), with the new version faster in 21 of 31 pairs. Treat this small compilation as inconclusive against the previous pass.

Medians use PHP 8.5.6 with OPcache on macOS arm64. The reference is Symfony `42c5c3beed`. The last column uses a separate 31-round comparison alternating the pass from `107e440d81` and its replacement with the same extension loaded. These measurements apply to container compilation. Warm requests use the generated container.

| Case | PHP µs | Extension µs | Time saved vs PHP | Time saved vs previous |
| --- | ---: | ---: | ---: | ---: |
| plain 4 | 0.351 | 0.127 | 63.92% | 6.58% |
| present 4 | 1.866 | 0.597 | 68.02% | 57.77% |
| alternatives 4 | 2.496 | 0.656 | 73.70% | 68.24% |
| class 4 | 1.496 | 0.983 | 34.30% | 8.65% |
| mixed 4 | 1.804 | 0.749 | 58.46% | 43.69% |
| missing 4 | 4.557 | 2.985 | 34.49% | 17.72% |
| forward 4 | 4.703 | 3.048 | 35.20% | 18.50% |
| reverse 4 | 6.338 | 3.367 | 46.88% | 36.62% |
| alias 4 | 3.280 | 0.773 | 76.43% | 72.70% |
| tree 4 | 11.869 | 8.109 | 31.68% | 16.75% |
| plain 64 | 2.502 | 0.264 | 89.46% | 4.11% |
| present 64 | 24.120 | 3.503 | 85.48% | 81.67% |
| alternatives 64 | 35.182 | 4.749 | 86.50% | 84.21% |
| class 64 | 18.982 | 8.745 | 53.93% | 36.04% |
| mixed 64 | 23.546 | 4.839 | 79.45% | 74.17% |
| missing 64 | 64.380 | 38.969 | 39.47% | 25.15% |
| forward 64 | 67.380 | 40.403 | 40.04% | 24.53% |
| reverse 64 | 546.282 | 102.822 | 81.18% | 80.81% |
| alias 64 | 287.939 | 36.157 | 87.44% | 87.34% |
| tree 64 | 712.108 | 266.243 | 62.61% | 61.00% |
| plain 256 | 9.213 | 0.867 | 90.59% | 3.52% |
| present 256 | 96.232 | 13.901 | 85.55% | 81.56% |
| alternatives 256 | 139.047 | 18.810 | 86.47% | 84.28% |
| class 256 | 74.078 | 34.234 | 53.79% | 37.19% |
| mixed 256 | 94.336 | 19.378 | 79.46% | 73.72% |
| missing 256 | 256.891 | 152.623 | 40.59% | 24.72% |
| forward 256 | 266.833 | 162.982 | 38.92% | 23.46% |
| reverse 256 | 8065.495 | 1193.961 | 85.20% | 85.09% |
| alias 256 | 4001.367 | 437.276 | 89.07% | 89.02% |
| tree 256 | 9492.656 | 2885.688 | 69.60% | 69.23% |
| compile 4 | 667.684 | 507.421 | 24.00% | -0.01% |
| compile 64 | 1327.083 | 742.375 | 44.06% | 2.79% |
| compile 256 | 3551.625 | 1639.056 | 53.85% | 3.98% |

## Abstract definitions and private aliases

[RemoveAbstractDefinitionsPass](../src/Symfony/Component/DependencyInjection/Compiler/RemoveAbstractDefinitionsPass.php) and [RemovePrivateAliasesPass](../src/Symfony/Component/DependencyInjection/Compiler/RemovePrivateAliasesPass.php) keep the original array of keys. The [Rust walk](src/dependency_injection/removal.rs) skips unused slots and entries that should stay. It stops at one removal or a possible callback. Resuming after the log call reads the next object's current flag. An alias added during the pass is outside the snapshot. A change in the visibility of an existing alias is visible immediately.

PHP still removes each entry and records the removed IDs. A discarded abstract definition can contain environment placeholders in its keys and values. Rust checks the array cast of the definition before skipping an otherwise unused expansion. Long strings containing `env_` in any ASCII case, objects, references, sparse arrays and trees outside the scan limits keep PHP's resolution and counters. The first long log message binds the namespace lookup in PHP. Ordinary private aliases can then use a ready message with the live compiler. Numeric IDs, potential environment markers and custom readers keep the builder's logging path.

### Removal checks

- Eight [additional tests](tests/RemovalPassTest.php) also pass against the pinned checkout. They cover ordering, lazy objects, changes made during traversal, exceptions, custom builders and environment accounting. The [integration check](integration/di-removal-passes.php) exercises packed slots and a namespace override separately from 4,096 repeated runs of both passes.
- Each of three local negative controls failed in the unchanged DependencyInjection suite with and without preload. Keeping every abstract definition caused six failures. Keeping every private alias caused ten. Ignoring all environment markers caused an error in `PhpDumperTest::testEnvInAbstractDefinitionIsIgnoredWhenDefinitionIsRemoved`.
- The correct extension matched all 2,247 original cases, 4,974 assertions and ten skips on PHP 8.5.6 and debug PHP 8.5.14. A local comparison covered 2,048 graphs per configuration with changing flags, exceptions during logging, object destruction and weak references. Each backend and each run with one helper disabled matched the pinned code on the same PHP build with and without preload. The pinned builds themselves differed in destruction order for 18 graphs during cycle collection.

### Removal measurements

Run the [benchmark](tools/benchmark-json-controller.py) with `--container-removals --rounds 31 --iterations 4096`. The [fixture](benchmarks/di-removal-passes.php) creates a fresh builder and compiler outside each pass timer. Keep retains all entries. First and last remove one entry, mixed removes every eighth, and dense removes every entry in the group. The fixture checks the exact order of removed IDs, the log count and the retained entries. The last three rows time complete compilation with the indicated number of abstract definitions and the same number of private aliases.

The first implementation took 11.53% to 15.41% longer than the preceding native build for dense alias lists. Returning a single string per alias improved dense cases but slowed down runs of public aliases. The final version skips public runs and prepares the log message with the next position. In the four-private-alias case the remaining difference was 21 ns per pass, from 1,226 ns to 1,247 ns. It took 27.68% less time than pinned PHP.

Medians use PHP 8.5.6 with OPcache on macOS arm64. The first comparison uses Symfony `42c5c3beed`. The last column comes from a separate 31-round comparison alternating the two PHP pass files at `771b2b8f7a` and their replacements with the same extension loaded. Negative savings indicate a longer running time. These are compilation workloads. Cached requests do not run these passes.

| Case | PHP µs | Extension µs | Time saved vs PHP | Time saved vs previous |
| --- | ---: | ---: | ---: | ---: |
| abstract keep 4 | 0.206 | 0.152 | 26.19% | 27.06% |
| abstract first 4 | 7.506 | 0.956 | 87.27% | 87.26% |
| abstract last 4 | 7.512 | 0.910 | 87.88% | 87.91% |
| abstract mixed 4 | 7.531 | 0.912 | 87.89% | 87.59% |
| abstract dense 4 | 28.931 | 2.901 | 89.97% | 89.76% |
| aliases keep 4 | 0.180 | 0.131 | 27.20% | 27.62% |
| aliases first 4 | 0.659 | 0.468 | 28.99% | 3.84% |
| aliases last 4 | 0.667 | 0.441 | 33.94% | 9.96% |
| aliases mixed 4 | 0.652 | 0.465 | 28.79% | 4.37% |
| aliases dense 4 | 1.746 | 1.263 | 27.68% | -1.69% |
| abstract keep 64 | 1.798 | 0.705 | 60.77% | 60.47% |
| abstract first 64 | 9.795 | 2.030 | 79.27% | 78.57% |
| abstract last 64 | 9.775 | 1.874 | 80.83% | 80.29% |
| abstract mixed 64 | 60.346 | 6.557 | 89.13% | 88.83% |
| abstract dense 64 | 462.738 | 41.483 | 91.04% | 90.70% |
| aliases keep 64 | 1.792 | 0.708 | 60.48% | 60.42% |
| aliases first 64 | 2.659 | 1.418 | 46.67% | 42.37% |
| aliases last 64 | 2.648 | 1.376 | 48.05% | 43.83% |
| aliases mixed 64 | 5.288 | 3.330 | 37.03% | 22.91% |
| aliases dense 64 | 25.035 | 17.543 | 29.93% | 1.79% |
| abstract keep 256 | 6.779 | 2.450 | 63.85% | 63.35% |
| abstract first 256 | 16.576 | 5.602 | 66.21% | 64.99% |
| abstract last 256 | 16.404 | 5.120 | 68.79% | 67.45% |
| abstract mixed 256 | 239.427 | 25.490 | 89.35% | 89.04% |
| abstract dense 256 | 1852.724 | 164.206 | 91.14% | 90.84% |
| aliases keep 256 | 6.839 | 2.521 | 63.14% | 62.80% |
| aliases first 256 | 9.219 | 4.700 | 49.01% | 48.62% |
| aliases last 256 | 9.115 | 4.536 | 50.23% | 48.51% |
| aliases mixed 256 | 20.909 | 12.992 | 37.86% | 24.06% |
| aliases dense 256 | 99.562 | 68.727 | 30.97% | 0.69% |
| compile 4 | 737.431 | 539.372 | 26.86% | 5.54% |
| compile 64 | 2029.989 | 942.135 | 53.59% | 28.76% |
| compile 256 | 6274.667 | 2365.084 | 62.31% | 38.58% |

## Lazy proxy resolution

[ResolveLazyProxyPass](../src/Symfony/Component/DependencyInjection/Compiler/ResolveLazyProxyPass.php) uses the [shared root traversal](../src/Symfony/Component/DependencyInjection/Compiler/AbstractRecursivePass.php) to skip definitions without a proxy argument. The walk resumes after each PHP callback so a callback can change a later definition. For an ordinary builder, [Rust](src/dependency_injection.rs) follows aliases and reads the lazy flag and class from the same live definition. An already lazy target keeps the original reference. Custom readers, missing classes and unresolved aliases return control to PHP. PHP expands parameters, checks types, handles explicit interfaces and registers the generated definition.

Four earlier passes can skip an unresolved proxy with a plain empty interface list if the service reference needs no work. These passes register subscribers, resolve parameter placeholders and inject required methods and properties. A resolved reference, explicit interfaces or a namespaced override of `array_filter` keeps the PHP validation calls. The proxy pass itself must still visit the argument.

### Lazy proxy checks

- Six [additional tests](tests/LazyProxyResolutionTest.php) cover nested definitions, aliases with numeric IDs, order, mutation, custom readers and recovery after an invalid union. The [integration check](integration/di-lazy-proxy.php) changes the target class and lazy flag over 4,096 iterations and separately checks all four calls to the overridden filter.
- In a local negative control, forcing the helper to report every target as already lazy produced eight failures and two errors in the original DependencyInjection suite with and without preload. The correct build matched the pinned 2,247 cases, 4,974 assertions and ten skips on PHP 8.5.6 and debug PHP 8.5.14 with both backends and both preload settings.
- A local controller took a lazy inventory service through two aliases. The four generated containers matched the pinned Symfony cache byte for byte. In 256 cycles per configuration the inventory stayed uninitialized during controller construction and initialized once for two calls. Fetching the shared service directly caused no extra construction.

### Lazy proxy measurements

Run the [benchmark](tools/benchmark-json-controller.py) with `--container-lazy-proxy --rounds 31 --iterations 4096`. The [fixture](benchmarks/di-lazy-proxy.php) restores proxy arguments before timing the pass. Plain and nested have no proxies. First and last activate one consumer, mixed activates every eighth and dense activates all. Aliases follows two links, lazy uses an already lazy target and explicit specifies an interface. The last three rows time the entire compilation of a fresh container. Construction of the last consumer happens outside the timer.

The first implementation took 3.11% longer than pinned PHP to compile 256 consumers. Skipping the repeated traversal of pending proxies removed that regression. Explicit interfaces still took up to 0.86% longer. Returning immediately for empty arrays in the proxy pass avoided that overhead. The table shows final medians on macOS arm64 with OPcache, PHP 8.5.6 and Symfony `42c5c3beed`. Compilation results include the other native passes. Cached requests do not run this pass.

| Case | PHP µs | Extension µs | Time saved vs PHP |
| --- | ---: | ---: | ---: |
| plain 4 | 3.372 | 0.465 | 86.22% |
| nested 4 | 7.658 | 0.755 | 90.14% |
| first 4 | 8.183 | 5.302 | 35.20% |
| last 4 | 7.225 | 4.321 | 40.19% |
| mixed 4 | 7.178 | 4.374 | 39.06% |
| dense 4 | 14.702 | 12.795 | 12.97% |
| aliases 4 | 16.509 | 12.915 | 21.77% |
| lazy 4 | 5.570 | 4.246 | 23.76% |
| explicit 4 | 14.125 | 12.866 | 8.91% |
| plain 64 | 35.682 | 2.800 | 92.15% |
| nested 64 | 103.271 | 7.928 | 92.32% |
| first 64 | 40.615 | 8.115 | 80.02% |
| last 64 | 40.316 | 7.295 | 81.91% |
| mixed 64 | 58.170 | 26.696 | 54.11% |
| dense 64 | 194.246 | 180.734 | 6.96% |
| aliases 64 | 223.651 | 184.934 | 17.31% |
| lazy 64 | 68.208 | 61.340 | 10.07% |
| explicit 64 | 186.592 | 181.973 | 2.48% |
| plain 256 | 139.135 | 10.344 | 92.57% |
| nested 256 | 411.482 | 30.529 | 92.58% |
| first 256 | 148.083 | 19.898 | 86.56% |
| last 256 | 145.898 | 17.182 | 88.22% |
| mixed 256 | 226.617 | 105.039 | 53.65% |
| dense 256 | 767.237 | 715.961 | 6.68% |
| aliases 256 | 891.482 | 735.437 | 17.50% |
| lazy 256 | 266.594 | 243.927 | 8.50% |
| explicit 256 | 743.990 | 715.388 | 3.84% |
| compile 4 | 1084.849 | 962.506 | 11.28% |
| compile 64 | 3802.302 | 3372.240 | 11.31% |
| compile 256 | 13199.583 | 11794.875 | 10.64% |

## Required methods and properties

[AutowireRequiredMethodsPass](../src/Symfony/Component/DependencyInjection/Compiler/AutowireRequiredMethodsPass.php) and [AutowireRequiredPropertiesPass](../src/Symfony/Component/DependencyInjection/Compiler/AutowireRequiredPropertiesPass.php) share the [root walk](../src/Symfony/Component/DependencyInjection/Compiler/AbstractRecursivePass.php). An abstract or non-autowired service can contain an autowired child. The [scanner](src/dependency_injection.rs) therefore checks its nested definitions before advancing. A callback can change a later service. Resuming the walk reads that service again.

The container still resolves the class and tracks resources before native selection. The [Rust selector](src/dependency_injection/required_members.rs) follows method prototypes and selects each visible member once in declaration order. The [Zend bridge](src/zend_bridge.c) reads linked class metadata without triggering an autoloader. Constructors are excluded. Only selected names are copied. PHP constructs attributes, checks configured calls and property visibility, propagates targets and applies priorities, including withers that run before setters. Custom passes and reflectors keep their PHP traversal or member enumeration. A namespaced `strtolower` can still observe all methods.

### Required member checks

- Seven [new tests](tests/RequiredMembersPassTest.php) exercise inherited attributes, trait aliases, explicit calls and null properties, inaccessible properties, nested services, callbacks, and exception recovery. An [integration fixture](integration/di-required-members.php) checks the native functions directly, including a namespace override.
- A separate build that discarded the selected members caused 22 failures and one error in the original tests with and without preloading. The correct build matched the 2,247 DependencyInjection cases on PHP 8.5.6 and debug PHP 8.5.14.
- Local comparisons covered 12,288 graphs processed twice with the extension enabled and disabled and each helper disabled independently. Another 4,096 reuse sequences checked mutations, exceptions, destructor order and weak references. The public and protected interfaces and all 54 compiler resources matched PHP.
- A controller received the same service through a required method and a required property while keeping its catalog lazy. All 12 generated caches were byte-identical across 720 requests. The separate cached controller comparison retained Doctrine, Twig and SQLite.
- PHP 8.5 warns when a boolean test encounters `NAN`. Skipping that test also suppressed callbacks that mutate later definitions. The shared scanner and parameter substitution now defer these values to PHP. The warning counts matched PHP in both required passes, the two tagged passes and the parameter pass.
- The first version revisited every child of each active definition. It took up to 9.19% longer than pinned PHP with a single required method and property per service. Reusing the Rust check for stable children removed the second traversal. In the subsequent 15 rounds the same three workloads took 18.34% to 20.49% less time than pinned PHP.

### Required member measurements

Run the [benchmark](tools/benchmark-json-controller.py) with `--container-required-members --rounds 31 --iterations 4096`. Each [case](benchmarks/di-required-members.php) measures the two passes together. The first and last cases activate one service. Empty enables autowiring on a class with no members. Dense enables it for every service on a class with one required method and property among ordinary members. Single retains only the two required members. The fixture clears prior injections outside the timer. The three complete compilations have public consumers of a shared source. Cached requests avoid these passes.

Medians use PHP 8.5.6 with OPcache on macOS arm64 and pinned PHP `42c5c3beed`. The last column compares with `98f3de6fd9` in 27 rounds at 3,072 iterations rotating the three builds with both passes loaded. Negative savings indicate a slower measurement.

| Case | PHP µs | Extension µs | Time saved vs PHP | Time saved vs previous |
| --- | ---: | ---: | ---: | ---: |
| plain 4 | 6.704 | 1.015 | 84.86% | 84.55% |
| references 4 | 8.916 | 1.146 | 87.15% | 86.07% |
| nested 4 | 17.685 | 1.625 | 90.81% | 90.14% |
| first 4 | 15.267 | 6.795 | 55.49% | 36.67% |
| last 4 | 11.980 | 4.698 | 60.79% | 53.33% |
| empty 4 | 12.429 | 8.613 | 30.70% | 29.08% |
| dense 4 | 26.133 | 17.703 | 32.26% | 36.17% |
| single 4 | 20.296 | 16.870 | 16.88% | 16.98% |
| plain 64 | 77.414 | 6.230 | 91.95% | 92.08% |
| references 64 | 99.394 | 8.408 | 91.54% | 91.73% |
| nested 64 | 236.394 | 16.410 | 93.06% | 92.82% |
| first 64 | 84.331 | 11.408 | 86.47% | 86.40% |
| last 64 | 83.581 | 10.395 | 87.56% | 87.69% |
| empty 64 | 173.742 | 124.280 | 28.47% | 28.48% |
| dense 64 | 371.186 | 267.832 | 27.84% | 36.83% |
| single 64 | 290.480 | 247.013 | 14.96% | 4.38% |
| plain 256 | 307.138 | 23.148 | 92.46% | 92.58% |
| references 256 | 391.706 | 31.771 | 91.89% | 92.05% |
| nested 256 | 990.349 | 63.987 | 93.54% | 93.26% |
| first 256 | 318.628 | 32.206 | 89.89% | 89.61% |
| last 256 | 315.966 | 28.539 | 90.97% | 91.14% |
| empty 256 | 707.997 | 495.318 | 30.04% | 29.09% |
| dense 256 | 1611.331 | 1066.982 | 33.78% | 38.65% |
| single 256 | 1219.198 | 1013.760 | 16.85% | 17.22% |
| compile 4 | 1327.910 | 1045.669 | 21.25% | -7.67% |
| compile 64 | 3034.490 | 1423.625 | 53.09% | 3.72% |
| compile 256 | 10274.694 | 4161.570 | 59.50% | 10.71% |

PHP-FPM used four persistent workers in rotating order. Each supplied 256 full compilations per size after eight warmups. The disabled worker used this build with both required helpers disabled. Each request verified how the passes were loaded, source paths, service IDs and the last consumer.

| Pass loading | Consumers | PHP µs | Previous µs | Disabled µs | Extension µs | Saved vs previous | Change vs disabled |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| autoload | 4 | 1585.5 | 1341.6 | 1289.6 | 1323.5 | 1.35% | -2.63% |
| autoload | 64 | 3250.3 | 2022.3 | 2056.6 | 1946.8 | 3.73% | 5.34% |
| autoload | 256 | 11766.1 | 6122.1 | 6280.0 | 5542.8 | 9.46% | 11.74% |
| loaded | 4 | 1861.9 | 1351.2 | 1344.2 | 1468.3 | -8.67% | -9.23% |
| loaded | 64 | 4677.6 | 2942.6 | 2766.1 | 2589.7 | 11.99% | 6.38% |
| loaded | 256 | 12011.0 | 6176.8 | 6374.1 | 6091.3 | 1.38% | 4.44% |
| preload | 4 | 1426.0 | 1204.0 | 1179.6 | 1311.9 | -8.96% | -11.21% |
| preload | 64 | 4447.9 | 2559.1 | 2626.3 | 2515.8 | 1.69% | 4.21% |
| preload | 256 | 11265.1 | 6182.1 | 6330.0 | 6027.8 | 2.50% | 4.77% |

A separate four-consumer comparison rotated the startup order across four new sets of workers. These pooled medians cover 2,048 more compilations per build and loading mode.

| Pass loading | PHP µs | Previous µs | Disabled µs | Extension µs |
| --- | ---: | ---: | ---: | ---: |
| Autoload | 1182.6 | 983.9 | 980.3 | 980.4 |
| Loaded | 1144.4 | 947.8 | 933.9 | 937.7 |
| Preload | 1415.8 | 1128.0 | 1107.3 | 1116.6 |

The first 21-round CLI run at 2,048 iterations overlapped dependency installation. It showed an 8.60% increase versus PHP for the four-consumer compilation. Repeating all 27 cases after installation at the same settings gave 18.02% to 93.21% lower times for the two passes and 13.96% to 53.69% lower compilation times versus PHP. A second 27-round rotation measured 847.0 µs for four consumers versus 842.8 µs previously and 1,082.8 µs for pinned PHP. For 64 and 256 consumers the new build saved 4.70% and 6.89% against the previous extension. With four consumers the initial PHP-FPM workers also disagreed about the gain over the previous build. All three larger repeats above favored the new build by 0.35% to 1.07% over the previous build. Results against the previous extension remain sensitive to the process and loading strategy.

For the four-consumer case a further experiment alternated the previous and new PHP passes in one worker with the new extension. Each request checked the source paths and whether the native cursor was active. After 32 warmups, 4,096 pairs yielded medians of 730.69 and 726.08 µs respectively. The median paired difference was -4.46 µs (new minus previous). In a separate CLI comparison, 40 fresh processes per build timed 64 compilations each after eight warmups. The medians in table order were 850.8, 544.4, 566.3, 549.9 µs.

The following comparisons used 128 PHP-FPM requests per worker and size. The first timed 64 pairs of passes per request with no autowired services.

| OPcache | Consumers | PHP µs | Previous µs | Disabled µs | Extension µs | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| normal | 4 | 10.869 | 9.657 | 10.340 | 1.180 | 87.78% |
| normal | 64 | 114.797 | 120.220 | 126.567 | 7.553 | 93.72% |
| normal | 256 | 438.623 | 457.528 | 485.409 | 30.888 | 93.25% |
| preload | 4 | 9.926 | 10.999 | 11.887 | 1.192 | 89.16% |
| preload | 64 | 97.852 | 99.701 | 106.930 | 7.552 | 92.43% |
| preload | 256 | 449.612 | 447.628 | 499.802 | 36.543 | 91.84% |

The second timed eight pairs per request on autowired services with one required method and one required property. It reset and verified every injection outside the timer.

| OPcache | Consumers | PHP µs | Previous µs | Disabled µs | Extension µs | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| normal | 4 | 20.380 | 20.023 | 20.761 | 16.229 | 18.95% |
| normal | 64 | 410.101 | 345.323 | 343.640 | 290.575 | 15.85% |
| normal | 256 | 1383.833 | 1432.469 | 1504.294 | 1325.161 | 7.49% |
| preload | 4 | 31.852 | 22.073 | 46.789 | 32.940 | -49.23% |
| preload | 64 | 425.487 | 401.609 | 404.050 | 271.974 | 32.28% |
| preload | 256 | 1202.896 | 1202.984 | 1160.391 | 915.417 | 23.90% |

In the four-service preload run the median rose by 3.42% against PHP. Both workers slowed during the run. Median PHP time per pair rose from about 20 µs in the first 32 requests to 56 µs in the last 32. The corresponding extension medians rose from 18 to 51 µs. Pairing by request gave an 18.85% median reduction versus PHP. The following repeat kept all samples and rotated startup order across four new sets of workers per mode. It used 512 requests per set, eight timed pairs of passes per request.

| OPcache | PHP µs | Previous µs | Disabled µs | Extension µs | Saved vs PHP | Median paired saving vs PHP |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| normal | 19.130 | 18.927 | 19.583 | 15.177 | 20.66% | 20.66% |
| preload | 19.016 | 18.823 | 19.614 | 15.229 | 19.91% | 19.93% |

## Compiler parameter resolution

[ResolveParameterPlaceHoldersPass](../src/Symfony/Component/DependencyInjection/Compiler/ResolveParameterPlaceHoldersPass.php) walks the definitions in service order. The [Rust implementation](src/dependency_injection/parameter_resolution.rs) recognizes literal values and whole placeholders. An argument such as `%port%` can resolve directly to an integer. Strings, booleans, floats and null keep their PHP types. Native array reconstruction keeps literal keys in insertion order. Keys that contain placeholders still go through PHP, where the last resolved occurrence wins.

The [definition scanner](src/dependency_injection.rs) checks nested arguments, properties and method calls. It can leave a literal array in place only if its internal cursor and next append index already agree with PHP. A [cursor over the root definitions](src/dependency_injection/tagged_iterators.rs) returns control to PHP before a dynamic visit. It resumes at the next slot and reads later definitions again so a callback can change them. PHP handles service IDs, aliases, final bag resolution and errors.

The [Zend adapter](src/zend_bridge.c) checks the bag type and property layout. Direct substitution requires a standard bag, no deprecated or required non-empty entries, compatible regex settings and previously bound PHP functions. Environment values, recursive placeholders, references to PHP variables and custom getters follow the PHP path. The helper can be disabled independently. The PHP implementation also runs with the preceding extension.

### Parameter resolution checks

- Seven [additional tests](tests/ParameterResolutionPassTest.php) cover type preservation, binary keys, cursor and append history, custom getters, array policy, exclusions and recovery after exceptions. An [integration fixture](integration/di-parameter-resolution.php) checks literal roots, direct substitutions and resumption after a callback.
- The 2,247 original DependencyInjection tests matched on PHP 8.5.6 and debug PHP 8.5.14 with and without preloading. Treating all strings as literal in an isolated build triggered 24 failures and one error in each mode.
- Local comparisons covered 12,288 graphs processed twice and 4,096 reuse sequences with weak references, mutations and interruptions. Additional checks exercised deprecations, required values, cycles, environment placeholders and namespaced array functions. The same 54 compiler resources appeared in order. Public and protected signatures matched the reference.
- A PHP controller received an integer parameter, a class map and an iterator. The controller handled 720 requests across 12 byte-identical generated caches. Cached controllers using Doctrine, Twig and SQLite matched across all four cache phases.
- The first prototype scanned some definitions twice and took up to 14.54% longer than pinned PHP with placeholders on only one service among 64 or 256 definitions. Resuming at the next service eliminated the extra scan in the repeated pass. The first PHP array reconstruction still binds the namespace functions.

### Parameter resolution measurements

Run the [benchmark tool](tools/benchmark-json-controller.py) with `--container-parameter-resolution --rounds 31 --iterations 4096`. The [fixture](benchmarks/di-parameter-resolution.php) resets the placeholders outside each timed pass. The first and last cases put four values on one service. Mixed sets them on every eighth service. Dense and indexed set them on every service in a list or a string-keyed array. The three full compilations use public consumers of a shared source with no placeholders. These passes run during compilation, so gains here do not predict warm controller latency.

Medians use PHP 8.5.6 with OPcache on macOS arm64 and pinned PHP `42c5c3beed`. A second run of 21 rounds at 2,048 iterations also measured lower times than PHP in all 27 cases. The last column uses 27 rounds at 3,072 iterations rotating pinned PHP, the previous extension `2acf55fa03` and this build with the pass loaded before timing.

| Case | PHP µs | Extension µs | Time saved vs PHP | Time saved vs previous |
| --- | ---: | ---: | ---: | ---: |
| plain 4 | 5.325 | 1.325 | 75.11% | 75.01% |
| references 4 | 8.067 | 1.378 | 82.92% | 83.12% |
| nested 4 | 16.800 | 1.739 | 89.65% | 89.63% |
| first 4 | 7.519 | 2.799 | 62.77% | 61.84% |
| last 4 | 7.518 | 2.569 | 65.83% | 65.27% |
| mixed 4 | 7.516 | 2.712 | 63.92% | 63.93% |
| dense 4 | 13.557 | 6.710 | 50.50% | 49.31% |
| indexed 4 | 13.949 | 6.860 | 50.82% | 48.28% |
| plain 64 | 63.311 | 10.233 | 83.84% | 84.07% |
| references 64 | 105.978 | 11.546 | 89.11% | 89.36% |
| nested 64 | 247.621 | 17.186 | 93.06% | 93.02% |
| first 64 | 66.186 | 11.692 | 82.33% | 82.25% |
| last 64 | 65.089 | 11.518 | 82.30% | 82.42% |
| mixed 64 | 80.460 | 21.028 | 73.87% | 73.48% |
| dense 64 | 192.298 | 94.876 | 50.66% | 47.71% |
| indexed 64 | 199.083 | 97.580 | 50.99% | 48.73% |
| plain 256 | 248.490 | 38.711 | 84.42% | 84.61% |
| references 256 | 420.167 | 43.708 | 89.60% | 89.84% |
| nested 256 | 989.485 | 66.917 | 93.24% | 93.15% |
| first 256 | 250.646 | 40.195 | 83.96% | 84.19% |
| last 256 | 250.930 | 39.958 | 84.08% | 84.20% |
| mixed 256 | 322.281 | 81.591 | 74.68% | 73.66% |
| dense 256 | 771.667 | 382.133 | 50.48% | 47.19% |
| indexed 256 | 798.484 | 387.326 | 51.49% | 48.70% |
| compile 4 | 1026.134 | 823.755 | 19.72% | 2.61% |
| compile 64 | 2665.396 | 1472.303 | 44.76% | 5.80% |
| compile 256 | 8755.778 | 4344.472 | 50.38% | 7.36% |

PHP-FPM used four persistent workers in rotating order. Each supplied 256 full compilations per size after eight warmups. The disabled worker used this build with only `symfony_rust_parameter_walk` disabled. Each request checked how the pass was loaded, its source path, service IDs and construction of the last consumer.

| Pass loading | Consumers | PHP µs | Previous µs | Disabled µs | Extension µs | Saved vs previous | Change vs disabled |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| autoload | 4 | 1101.4 | 898.5 | 909.0 | 890.6 | 0.88% | 2.02% |
| autoload | 64 | 3033.3 | 1926.2 | 1934.8 | 1848.3 | 4.05% | 4.47% |
| autoload | 256 | 9012.0 | 5064.7 | 5107.4 | 4816.4 | 4.90% | 5.70% |
| loaded | 4 | 1105.9 | 905.0 | 908.4 | 891.1 | 1.53% | 1.89% |
| loaded | 64 | 3032.1 | 1922.9 | 1917.7 | 1849.0 | 3.84% | 3.58% |
| loaded | 256 | 9048.9 | 5095.8 | 5105.1 | 4782.1 | 6.16% | 6.33% |
| preload | 4 | 1104.1 | 900.8 | 906.6 | 894.2 | 0.73% | 1.37% |
| preload | 64 | 3024.0 | 1910.2 | 1927.2 | 1843.1 | 3.51% | 4.37% |
| preload | 256 | 9023.1 | 5077.3 | 5089.6 | 4797.0 | 5.52% | 5.75% |

A separate four-consumer comparison rotated the startup order across four new sets of workers. These pooled medians cover 2,048 more compilations per build and loading mode.

| Pass loading | PHP µs | Previous µs | Disabled µs | Extension µs |
| --- | ---: | ---: | ---: | ---: |
| Autoload | 1172.4 | 974.1 | 968.8 | 963.2 |
| Loaded | 1185.6 | 983.3 | 976.4 | 979.4 |
| Preload | 1200.0 | 994.6 | 994.5 | 981.9 |

The initial PHP-FPM medians saved 0.73% to 6.16% compared with the previous build and 19.01% to 47.15% compared with pinned PHP. With the pass already loaded, the pooled four-consumer median was 0.40% below the previous build and 0.30% above the worker with the helper disabled. A follow-up alternated both PHP revisions inside one PHP-FPM worker using the same new extension. After 32 warmup pairs it measured 4,096 pairs, reversing their order on every pair. Each request verified the source file, use of the helper and the resulting service list. With the previous PHP pass, the container took 880.31 µs to compile. With the new pass it took 871.19 µs. The median paired difference was -8.56 µs (new minus previous).

In a separate CLI comparison with four consumers, each of 40 fresh processes per build ran 64 timed compilations after eight warmups. The medians in table order were 880.8, 593.7, 603.8, 590.5 µs.

Two further PHP-FPM comparisons used 128 requests per worker and size. The first timed 64 passes per request on the public consumers with no placeholders.

| OPcache | Consumers | PHP µs | Previous µs | Disabled µs | Extension µs | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| normal | 4 | 7.785 | 7.943 | 8.711 | 1.555 | 80.42% |
| normal | 64 | 87.118 | 88.329 | 96.788 | 11.650 | 86.81% |
| normal | 256 | 340.104 | 344.255 | 373.735 | 44.353 | 87.12% |
| preload | 4 | 7.716 | 7.955 | 8.653 | 1.556 | 80.44% |
| preload | 64 | 86.872 | 89.009 | 96.320 | 11.532 | 87.04% |
| preload | 256 | 333.579 | 343.611 | 374.897 | 44.185 | 87.14% |

The second timed eight passes per request. Each service received an integer, a boolean, null and a string via four placeholders. The fixture reset and checked the arguments outside the timer on every pass.

| OPcache | Consumers | PHP µs | Previous µs | Disabled µs | Extension µs | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| normal | 4 | 14.172 | 13.578 | 14.300 | 7.156 | 47.30% |
| normal | 64 | 194.940 | 187.471 | 195.344 | 95.935 | 48.83% |
| normal | 256 | 779.052 | 736.469 | 774.664 | 385.940 | 47.60% |
| preload | 4 | 13.831 | 13.349 | 13.938 | 6.990 | 47.64% |
| preload | 64 | 193.445 | 184.857 | 191.971 | 95.482 | 48.35% |
| preload | 256 | 773.831 | 731.586 | 769.237 | 385.602 | 47.29% |

## Tagged class map resolution

[ResolveTaggedClassMapArgumentPass](../src/Symfony/Component/DependencyInjection/Compiler/ResolveTaggedClassMapArgumentPass.php) and [ResolveTaggedIteratorArgumentPass](../src/Symfony/Component/DependencyInjection/Compiler/ResolveTaggedIteratorArgumentPass.php) share a [private traversal method](../src/Symfony/Component/DependencyInjection/Compiler/AbstractRecursivePass.php). The [Rust walk](src/dependency_injection/tagged_iterators.rs) stops before a live argument. PHP reads the resource tags, exclusions, repeated attributes and parameter values in their original order. Resolving an index can add a nested map to a later definition.

For unconstrained rows the [adapter](src/dependency_injection.rs) uses the [Rust priority sort](src/dependency_injection/tagged_order.rs). Higher priorities come first. Ties use the position within the resource's own tag list, then registration order. The [Zend bridge](src/zend_bridge.c) inserts the first class for each PHP array key directly from the ranked rows. Integer `7` and string `"7"` address the same element. String `"007"` remains distinct.

PHP keeps the original sort for constraints, mixed comparisons and custom functions. It also handles key conversions that can emit diagnostics or throw. The pass binds its namespaced `uasort` call on first use. A map is replaced only after successful resolution. The shared traversal preserves iterator exclusions, callbacks and the original lifetime of removed definitions.

### Class map checks

- The six [additional tests](tests/TaggedClassMapPassTest.php) cover tie breaking, numeric and binary keys, constraints, mixed comparisons, live mutations and recovery from invalid keys. The [integration script](integration/di-tagged-class-maps.php) checks native projection, unsupported rows and a namespaced sort that observes the complete list.
- Skipping the priority sort in a separate build made four original DI tests fail in each OPcache mode. The full 2,247 cases matched with the working implementation on PHP 8.5.6 and debug PHP 8.5.14, with and without preloading.
- Local comparisons matched PHP on 12,288 two-pass graphs and 4,096 reuse sequences. The latter cover destructor order, later mutations, interruptions and weak references. A controller receiving both a class map and a service iterator served 720 requests from relocated caches. All 12 generated files were byte-identical. A separate Composer installation with an authoritative class map ran both passes. The generated container and 40 controller responses matched after rollback to PHP.
- The first attempt at sharing traversal used a new trait. It added a file to the resources tracked during compilation. With four consumers and the same extension in one PHP-FPM worker, that version took 0.54% longer with the map pass loaded and 0.30% longer with both passes loaded. Moving the private method to the existing recursive pass restored the original 54 resources in the same order. Only the two exact tagged pass classes can use the shortcut. The public and protected signatures, properties, implemented interfaces and trait lists of all three classes matched pinned PHP.
- In the first prototype the dense 64-consumer case took 4.55% longer than the previous build. Skipping the constraint loop for plain attributes with no defaults or targets reduced the median by 14.26% against that build in the next 18 rounds. The final runs below also include the smaller and larger dense cases.

### Class map measurements

Run the [benchmark tool](tools/benchmark-json-controller.py) with `--container-tagged-class-maps --rounds 31 --iterations 4096`. The [fixture](benchmarks/di-tagged-class-maps.php) varies the position and density of map arguments. The ordered and duplicate cases resolve one map over the indicated number of resources. The latter gives every key two candidates with different priorities. The three full compilations use public consumers of a shared source and have no tagged arguments. A cached request skips these passes.

Medians use PHP 8.5.6 with OPcache on macOS arm64 and pinned PHP `42c5c3beed`. A second run of 21 rounds at 2,048 iterations also measured lower times than PHP in all 27 cases. The last column uses a separate 27-round comparison at 3,072 iterations rotating pinned PHP, the previous extension `accbe13ce5` and this build. That comparison loaded both passes from the expected sources before timing. An earlier run preloaded the iterator pass only on the previous extension and measured a 1.41% increase for four consumers. The corrected run below uses the same loading policy throughout.

| Case | PHP µs | Extension µs | Time saved vs PHP | Time saved vs previous |
| --- | ---: | ---: | ---: | ---: |
| plain 4 | 3.858 | 0.509 | 86.82% | 86.64% |
| nested 4 | 10.072 | 0.781 | 92.25% | 92.14% |
| first 4 | 5.994 | 2.431 | 59.45% | 55.73% |
| last 4 | 5.909 | 2.312 | 60.87% | 56.79% |
| mixed 4 | 10.727 | 2.574 | 76.00% | 73.70% |
| dense 4 | 12.135 | 7.875 | 35.10% | 19.52% |
| ordered 4 | 5.254 | 3.030 | 42.34% | 31.12% |
| duplicates 4 | 5.334 | 3.095 | 41.97% | 31.63% |
| plain 64 | 44.710 | 2.721 | 93.91% | 93.90% |
| nested 64 | 145.853 | 7.273 | 95.01% | 94.72% |
| first 64 | 50.273 | 4.800 | 90.45% | 89.75% |
| last 64 | 49.710 | 4.675 | 90.60% | 89.91% |
| mixed 64 | 170.899 | 22.921 | 86.59% | 83.91% |
| dense 64 | 326.518 | 129.831 | 60.24% | 14.15% |
| ordered 64 | 53.874 | 26.109 | 51.54% | 36.80% |
| duplicates 64 | 55.597 | 25.943 | 53.34% | 40.29% |
| plain 512 | 348.734 | 19.135 | 94.51% | 94.46% |
| nested 512 | 1164.917 | 55.511 | 95.23% | 94.91% |
| first 512 | 375.391 | 23.433 | 93.76% | 93.36% |
| last 512 | 375.204 | 22.776 | 93.93% | 93.59% |
| mixed 512 | 2505.990 | 278.620 | 88.88% | 77.78% |
| dense 512 | 11639.255 | 1833.703 | 84.25% | 5.47% |
| ordered 512 | 491.094 | 208.885 | 57.47% | 48.50% |
| duplicates 512 | 531.469 | 204.443 | 61.53% | 52.82% |
| compile 4 | 1074.863 | 887.194 | 17.46% | 2.59% |
| compile 64 | 2753.114 | 1581.667 | 42.55% | 2.81% |
| compile 256 | 9043.000 | 4856.569 | 46.29% | 2.88% |

PHP-FPM used four persistent workers in rotating order. Each supplied 256 full compilations per size after eight warmups. The disabled worker used the new build with only the class map projection disabled. Both new workers used the same Rust traversal. Compilations without tagged arguments do not call the projection, so differences between those two workers reflect timing variation. All workers loaded the pass in the same way, either during compilation, before starting the timer or through OPcache preload. Each request checked the initial loading state, source path, service IDs and construction of the last consumer.

| Pass loading | Consumers | PHP µs | Previous µs | Disabled µs | Extension µs | Saved vs previous | Change vs disabled |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| autoload | 4 | 1120.5 | 907.6 | 913.8 | 910.5 | -0.32% | 0.36% |
| autoload | 64 | 3113.9 | 2045.1 | 1969.3 | 1973.5 | 3.50% | -0.21% |
| autoload | 256 | 9126.1 | 5339.9 | 5155.3 | 5146.9 | 3.61% | 0.16% |
| loaded | 4 | 1114.5 | 923.6 | 907.3 | 908.2 | 1.67% | -0.10% |
| loaded | 64 | 3068.1 | 1987.6 | 1947.2 | 1957.6 | 1.51% | -0.54% |
| loaded | 256 | 8981.7 | 5214.7 | 5071.5 | 5044.8 | 3.26% | 0.53% |
| preload | 4 | 1114.4 | 901.6 | 896.1 | 907.1 | -0.61% | -1.23% |
| preload | 64 | 3038.5 | 1968.2 | 1919.1 | 1936.0 | 1.64% | -0.88% |
| preload | 256 | 9078.4 | 5223.3 | 5023.0 | 5068.9 | 2.96% | -0.91% |

A separate four-consumer comparison rotated the startup order across four new sets of workers. These pooled medians cover 2,048 more compilations per build and loading mode.

| Pass loading | PHP µs | Previous µs | Disabled µs | Extension µs |
| --- | ---: | ---: | ---: | ---: |
| Autoload | 1113.2 | 910.7 | 914.2 | 907.8 |
| Loaded | 1103.9 | 903.1 | 906.0 | 900.6 |
| Preload | 1105.2 | 908.4 | 897.3 | 899.9 |

For four consumers the initial runs took 0.32% longer than the previous extension with autoloading and 0.61% longer with preload. The pooled runs saved 0.32%, 0.28% and 0.94% in the three modes. Differences of a few microseconds varied in both directions between worker groups.

An additional control alternated the old and new PHP passes in the same worker with the current extension, changing the order of each pair. Both versions ran 4,096 times after 32 warmups, first with the map pass loaded and then with both tagged passes loaded. Each request checked both PHP source paths and the resulting services. The last column reports the median of the paired time differences. Negative values mean the new PHP code completed sooner.

| Loaded passes | Previous PHP code µs | New PHP code µs | Time saved | Paired difference µs |
| --- | ---: | ---: | ---: | ---: |
| map | 854.71 | 854.00 | 0.08% | -3.15 |
| both | 846.75 | 842.52 | 0.50% | -5.88 |

In a separate CLI comparison with four consumers, each of 40 fresh processes per build ran 64 timed compilations after eight warmups. The medians in table order were 830.0, 557.6, 559.8, 557.6 µs.

The following PHP-FPM measurements use 128 requests per worker and size. The first table times 64 passes per request on the public consumers with no tagged arguments.

| OPcache | Consumers | PHP µs | Previous µs | Disabled µs | Extension µs | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| normal | 4 | 5.093 | 5.098 | 0.512 | 0.512 | 89.96% |
| normal | 64 | 57.127 | 56.912 | 3.271 | 3.260 | 94.27% |
| normal | 256 | 222.165 | 222.416 | 12.153 | 12.099 | 94.56% |
| preload | 4 | 5.082 | 5.082 | 0.508 | 0.508 | 89.99% |
| preload | 64 | 57.065 | 56.797 | 3.273 | 3.284 | 94.22% |
| preload | 256 | 222.885 | 222.763 | 12.190 | 12.161 | 94.54% |

The second table times eight passes per request on one consumer with a tagged class map and duplicate keys. Each request checks the selected classes and their order.

| OPcache | Resources | PHP µs | Previous µs | Disabled µs | Extension µs | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| normal | 4 | 5.557 | 4.711 | 3.859 | 3.365 | 28.58% |
| normal | 64 | 55.641 | 44.300 | 39.229 | 26.323 | 40.58% |
| normal | 256 | 246.128 | 199.966 | 180.768 | 101.037 | 49.47% |
| preload | 4 | 5.601 | 4.690 | 3.826 | 3.354 | 28.48% |
| preload | 64 | 55.719 | 44.109 | 38.940 | 26.349 | 40.26% |
| preload | 256 | 246.237 | 200.380 | 181.979 | 100.599 | 49.80% |

## Tagged iterator resolution

[ResolveTaggedIteratorArgumentPass](../src/Symfony/Component/DependencyInjection/Compiler/ResolveTaggedIteratorArgumentPass.php) now asks a [Rust iterator](src/dependency_injection/tagged_iterators.rs) which service needs PHP next. The [adapter](src/dependency_injection.rs) skips deleted and excluded entries and scans ordinary definitions. Rust remembers the last active ID even when none of those services contains a tagged iterator. PHP keeps the original array of roots alive inside `processValue`, so a removed definition is released while the container is still bound.

The walk stops before a tagged argument, a custom object or a value the scanner cannot classify. PHP resolves priorities, indexes, exclusions and callbacks in visit order. Rust reads later definitions only when PHP resumes traversal. A custom `hasTag()` can inspect the preceding ID. If the first scan encounters such a definition it delegates the whole walk to PHP. After a visit it delegates that single root without repeating earlier callbacks. Subclasses and active observers retain PHP traversal.

The [Zend bridge](src/zend_bridge.c) finds the next matching tag and reads the exclusion marker in one call. Rust applies the [selection rules](#service-and-resource-tags). An unsupported definition discards partial results and lets PHP repeat the lookup. This avoids caching tag maps across callbacks.

### Tagged iterator checks

- Seven [additional tests](tests/TaggedIteratorPassTest.php) cover the last active ID, nested exclusions, shared arguments, mutations, destructor order, custom readers and recovery after an exception. The [integration cases](integration/di-tagged-iterators.php) compare ordinary, nested and mutable definitions.
- The complete DI suite matched across PHP and the extension with and without preloading on release and debug builds. Skipping live visits in a separate build caused 27 original DI failures in each OPcache mode, including the original tagged iterator tests.
- Local comparisons matched 12,288 graphs and 4,096 reuse sequences on both PHP builds. A generated controller resolved two timezone services in priority order across 720 requests with relocated caches. The Doctrine, Twig and SQLite storefront also matched across four cache phases and four backend sequences.
- In a separate 17-round comparison with 1,024 iterations, the 14 [tag lookup cases](benchmarks/di-tagged-services.php) saved 38.11% to 83.57% against pinned PHP and 8.63% to 35.21% against the previous extension.

### Tagged iterator measurements

Run the [benchmark tool](tools/benchmark-json-controller.py) with `--container-tagged-iterators --rounds 31 --iterations 4096`. The [fixture](benchmarks/di-tagged-iterators.php) times one pass over consumers with no iterators, nested references, a single tagged iterator at either end, one in eight, or one per consumer. It clears each iterator outside the timer and checks service order. The three compilation cases build fresh containers with a shared source and public consumers that have no tagged arguments. These measure the cost of the pass when a search finds no work.

Medians use PHP 8.5.6 with OPcache on macOS arm64 and pinned PHP `42c5c3beed`. A second run of 21 rounds at 2,048 iterations also measured lower times than PHP in all 21 cases. The last column uses a separate 21-round comparison rotating pinned PHP, the previous extension `1781bf6975` and this build.

| Case | PHP µs | Extension µs | Time saved vs PHP | Time saved vs previous |
| --- | ---: | ---: | ---: | ---: |
| plain 4 | 3.960 | 0.416 | 89.49% | 89.08% |
| nested 4 | 8.798 | 0.706 | 91.98% | 91.51% |
| first 4 | 6.522 | 2.650 | 59.36% | 53.90% |
| last 4 | 6.437 | 2.582 | 59.88% | 54.99% |
| mixed 4 | 10.027 | 2.899 | 71.09% | 67.54% |
| dense 4 | 13.503 | 9.330 | 30.91% | 13.98% |
| plain 64 | 36.835 | 2.597 | 92.95% | 92.67% |
| nested 64 | 109.270 | 7.085 | 93.52% | 93.05% |
| first 64 | 41.982 | 5.023 | 88.04% | 86.97% |
| last 64 | 41.605 | 4.944 | 88.12% | 87.19% |
| mixed 64 | 140.015 | 25.479 | 81.80% | 77.91% |
| dense 64 | 339.064 | 154.921 | 54.31% | 16.26% |
| plain 512 | 280.615 | 18.922 | 93.26% | 93.03% |
| nested 512 | 878.162 | 55.250 | 93.71% | 93.16% |
| first 512 | 305.156 | 23.526 | 92.29% | 91.84% |
| last 512 | 300.417 | 22.969 | 92.35% | 91.86% |
| mixed 512 | 2231.104 | 300.698 | 86.52% | 75.13% |
| dense 512 | 11551.026 | 2040.443 | 82.34% | 46.41% |
| compile 4 | 1025.172 | 835.708 | 18.48% | 2.85% |
| compile 64 | 2691.333 | 1574.125 | 41.51% | 3.87% |
| compile 256 | 8871.778 | 4795.292 | 45.95% | 5.42% |

PHP-FPM used four persistent workers in rotating order. Each supplied 256 full compilations per size after eight warmups. The disabled worker used the new build with the iterator helper disabled. All workers loaded the pass in the same way, either during compilation, before starting the timer or through OPcache preload. Each request checked the initial loading state, source path, service IDs and construction of the last consumer.

| Pass loading | Consumers | PHP µs | Previous µs | Disabled µs | Extension µs | Saved vs previous | Saved vs disabled |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| autoload | 4 | 1130.0 | 934.9 | 940.6 | 926.7 | 0.87% | 1.48% |
| autoload | 64 | 3082.9 | 2072.7 | 2070.1 | 2032.8 | 1.92% | 1.80% |
| autoload | 256 | 9161.6 | 5469.8 | 5440.0 | 5307.6 | 2.96% | 2.43% |
| loaded | 4 | 1123.6 | 919.6 | 910.7 | 911.2 | 0.92% | -0.06% |
| loaded | 64 | 3033.3 | 2015.2 | 2033.0 | 1990.0 | 1.25% | 2.11% |
| loaded | 256 | 9008.8 | 5392.7 | 5385.2 | 5258.0 | 2.50% | 2.36% |
| preload | 4 | 1110.9 | 918.0 | 907.8 | 907.6 | 1.13% | 0.02% |
| preload | 64 | 3067.7 | 2038.6 | 2028.0 | 1994.9 | 2.14% | 1.63% |
| preload | 256 | 9043.9 | 5475.6 | 5430.5 | 5235.6 | 4.38% | 3.59% |

A separate four-consumer comparison rotated the startup order across four new sets of workers. These pooled medians cover 2,048 more compilations per build and loading mode.

| Pass loading | PHP µs | Previous µs | Disabled µs | Extension µs |
| --- | ---: | ---: | ---: | ---: |
| Autoload | 1116.6 | 922.5 | 924.5 | 916.7 |
| Loaded | 1108.3 | 918.9 | 913.6 | 907.4 |
| Preload | 1105.5 | 910.8 | 906.9 | 904.5 |

For four consumers with the pass already loaded, the first run took 0.52 µs longer than disabling just the iterator helper. The extra runs saved 6.21 µs in this mode. Individual groups of 512 varied in both directions. This difference is small compared with the cost of the full compilation.

In a separate CLI comparison, 40 fresh processes per build each ran 64 timed four-consumer compilations after eight warmups. The medians in the same column order were 834.2, 568.9, 564.2, 556.8 µs. The disabled build still batches empty service tag maps.

The isolated pass on public consumers below used 128 measured requests per worker and size, each timing 64 calls after warmup. Requests using a cached container skip this pass.

| OPcache | Consumers | PHP µs | Previous µs | Disabled µs | Extension µs | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| normal | 4 | 3.972 | 3.980 | 4.182 | 0.410 | 89.70% |
| normal | 64 | 44.369 | 44.638 | 46.453 | 3.223 | 92.78% |
| normal | 256 | 172.230 | 171.982 | 180.297 | 12.350 | 92.82% |
| preload | 4 | 3.967 | 3.984 | 4.174 | 0.413 | 89.64% |
| preload | 64 | 44.390 | 44.430 | 46.503 | 3.232 | 92.72% |
| preload | 256 | 172.139 | 173.401 | 180.285 | 12.352 | 92.88% |

## Preload exclusions

[ResolveNoPreloadPass](../src/Symfony/Component/DependencyInjection/Compiler/ResolveNoPreloadPass.php) decides which services will receive `container.no_preload`. The [Rust implementation](src/dependency_injection/no_preload.rs) starts with public services and direct targets of public aliases. It follows strong references with an explicit stack and marks each service before queueing it. The [adapter](src/dependency_injection.rs) checks nested definitions and traverses supported arguments, properties, method calls, factories and configurators. An alias to another alias does not add a root.

A blocked service stops the walk and receives another exclusion on every pass. Deprecated definitions and services with errors stop the walk without receiving a tag. After traversal Rust reuses the empty stack to collect unreachable or blocked definitions in registration order. PHP applies the tags. The [bridge](src/zend_bridge.c) shares the guarded definition table reader and the service list writer with other passes.

The original PHP traversal handles custom classes, shared definitions, existing temporary markers, unsupported wrappers, observable setters and function overrides. This preserves the effects of a destructor during marker removal. The pass still binds `array_pop` on its first invocation and clears the container and both queues in a `finally` block.

### Preload checks

- The [additional tests](tests/NoPreloadPassTest.php) cover numeric IDs, aliases, cycles, weak references, barriers, shared objects and recovery after an exception. The [integration script](integration/di-no-preload.php) checks early and late function binding.
- Both OPcache modes matched all 2,247 original DI cases with 4,974 assertions and 10 unchanged skips. Disabling traversal of private targets in an isolated build caused three original tests to fail in each mode.
- Release and debug PHP matched 12,288 generated graphs and 4,096 reuse sequences, including checks that containers and definitions were released. The [cached application](mvc-runtime/shop.php) matched across four cache phases and four backend sequences with Doctrine, Twig and SQLite.
- A local variant of the [subscriber controller](integration/di-subscriber-controller.php) verified duplicate exclusion tags on a dispatcher and no exclusion on the kernel, resolver, container or page. All 12 cache files were identical. Relocated caches served 720 requests across nine producer and consumer pairs, two PHP builds and both preload modes.
- A separate Rust consumer matched PHP and both extension builds on 4,096 combinations of public, blocked and deprecated services with cycles and public aliases.

### Preload measurements

Run the [benchmark](benchmarks/di-no-preload.php) with [the runner](tools/benchmark-json-controller.py) and `--container-no-preload --rounds 31 --iterations 4096`. Tag setup is outside the timer. Plain contains private services without references. Public makes each service a root. Chain follows dependencies from the first service. Alias exposes each service through a public alias. Weak references leave targets unreachable. Mixed alternates nested definitions and method calls, with a barrier halfway through. Full compilation measures all passes on public consumers of one service.

Medians use PHP 8.5.6 with OPcache on macOS arm64 and pinned PHP `42c5c3beed`. A second run of 21 rounds at 2,048 iterations also measured lower times than PHP in all 21 cases. The last column uses a separate 21-round comparison rotating pinned PHP, the previous extension `e42dadf889` and this build.

| Case | PHP µs | Extension µs | Time saved vs PHP | Time saved vs previous |
| --- | ---: | ---: | ---: | ---: |
| plain 4 | 1.736 | 0.773 | 55.51% | 53.17% |
| public 4 | 4.620 | 0.572 | 87.62% | 87.43% |
| chain 4 | 5.387 | 0.589 | 89.07% | 88.73% |
| alias 4 | 5.104 | 0.677 | 86.73% | 86.26% |
| weak 4 | 2.698 | 0.707 | 73.78% | 72.83% |
| mixed 4 | 5.042 | 0.756 | 85.01% | 83.84% |
| plain 64 | 11.055 | 8.116 | 26.58% | 22.38% |
| public 64 | 55.762 | 5.181 | 90.71% | 90.59% |
| chain 64 | 72.142 | 6.163 | 91.46% | 91.00% |
| alias 64 | 62.577 | 6.745 | 89.22% | 89.20% |
| weak 64 | 11.864 | 7.852 | 33.82% | 34.18% |
| mixed 64 | 58.034 | 8.064 | 86.10% | 85.17% |
| plain 512 | 81.552 | 62.359 | 23.53% | 22.13% |
| public 512 | 440.505 | 38.073 | 91.36% | 91.20% |
| chain 512 | 564.005 | 48.802 | 91.35% | 90.85% |
| alias 512 | 490.172 | 50.484 | 89.70% | 89.62% |
| weak 512 | 81.906 | 61.339 | 25.11% | 25.25% |
| mixed 512 | 453.396 | 64.031 | 85.88% | 84.80% |
| compile 4 | 1039.829 | 846.027 | 18.64% | 0.25% |
| compile 64 | 2712.979 | 1618.927 | 40.33% | 1.68% |
| compile 256 | 8728.500 | 5052.597 | 42.11% | 5.00% |

PHP-FPM used four persistent workers in rotating order. Each supplied 256 full compilations per size after eight warmups. The disabled worker used the new build with the preload helper disabled. All workers loaded the pass in the same way, either during compilation, before starting the timer or through OPcache preload. Each request checked the initial loading state, source path, service IDs and construction of the last consumer.

| Pass loading | Consumers | PHP µs | Previous µs | Disabled µs | Extension µs | Saved vs previous | Saved vs disabled |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| autoload | 4 | 1158.2 | 957.6 | 957.4 | 935.8 | 2.28% | 2.26% |
| autoload | 64 | 3081.0 | 2139.4 | 2120.1 | 2051.6 | 4.10% | 3.23% |
| autoload | 256 | 9028.8 | 5674.8 | 5643.8 | 5428.9 | 4.33% | 3.81% |
| loaded | 4 | 1094.0 | 908.8 | 915.9 | 908.9 | -0.01% | 0.77% |
| loaded | 64 | 3038.0 | 2093.4 | 2051.3 | 2026.5 | 3.20% | 1.21% |
| loaded | 256 | 9026.1 | 5691.6 | 5670.6 | 5448.5 | 4.27% | 3.92% |
| preload | 4 | 1105.0 | 913.5 | 913.6 | 903.9 | 1.06% | 1.06% |
| preload | 64 | 3087.3 | 2109.7 | 2116.7 | 2051.5 | 2.76% | 3.08% |
| preload | 256 | 9120.0 | 5769.0 | 5804.9 | 5545.0 | 3.88% | 4.48% |

A separate four-consumer comparison rotated the startup order across four new sets of workers. These pooled medians cover 2,048 more compilations per build and loading mode.

| Pass loading | PHP µs | Previous µs | Disabled µs | Extension µs |
| --- | ---: | ---: | ---: | ---: |
| Autoload | 1151.6 | 966.1 | 959.6 | 951.3 |
| Loaded | 1128.8 | 931.9 | 928.5 | 924.3 |
| Preload | 1144.2 | 947.3 | 945.1 | 943.7 |

In the first loaded four-consumer run the extension took 0.01% longer than the previous build. The larger repeat above saved 0.82%. These small differences are sensitive to worker order. A separate CLI run across 40 fresh processes per build timed 64 compilations after eight warmups. Median times in microseconds were 833.3 for pinned PHP, 569.8 for the previous build, 571.9 with the helper disabled and 565.2 with it enabled.

The isolated pass on public consumers below used 128 measured requests per worker and size, each timing 64 calls after warmup. Requests using a cached container skip this pass.

| OPcache | Consumers | PHP µs | Previous µs | Disabled µs | Extension µs | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| normal | 4 | 6.367 | 6.203 | 6.190 | 0.535 | 91.37% |
| normal | 64 | 69.423 | 68.450 | 68.484 | 3.623 | 94.71% |
| normal | 256 | 272.939 | 266.833 | 265.804 | 13.124 | 95.08% |
| preload | 4 | 6.294 | 6.186 | 6.226 | 0.533 | 91.38% |
| preload | 64 | 69.205 | 67.632 | 68.041 | 3.640 | 94.62% |
| preload | 256 | 270.808 | 265.338 | 266.486 | 13.083 | 95.07% |

## Hot path propagation

[ResolveHotPathPass](../src/Symfony/Component/DependencyInjection/Compiler/ResolveHotPathPass.php) propagates `container.hot_path` from a service to its dependencies before the container is dumped. On ordinary definitions, the [Rust implementation](src/dependency_injection/hot_path.rs) records the initial tags and the last visited root. An explicit stack follows strong references. Marking a target before pushing it prevents a cycle or two references to the same service from adding the tag twice. An excluded service can receive a tag but cannot pass it on. Deprecated roots lose the tag and cannot become targets.

The [adapter](src/dependency_injection.rs) reads constructor arguments, properties, method calls, nested definitions and supported factory and configurator arrays. A lazy proxy contributes only its resolved reference. Iterators, closures and service locators stop this traversal. Zend resolves service IDs against the original table, preserving numeric keys and leading zeroes.

PHP applies the changes only after the plan succeeds. It still clears the tag on `service_container` after traversal. The [bridge](src/zend_bridge.c) checks for the ordinary empty tag before scheduling its removal. Releasing attributes may call a destructor that adds an edge to an already visited service. PHP handles that case in the original order. Custom definitions, containers and passes, shared definition objects during additions, unknown wrappers and noncanonical setters also keep PHP traversal.

### Hot path checks

- [Additional tests](tests/HotPathPassTest.php) cover cycles, excluded targets, numeric IDs, weak references, lazy proxies, shared definitions and recovery after an exception. The [integration script](integration/di-hot-path.php) checks a cycle, a proxy and a destructor that changes the outcome of the next pass.
- All 2,247 original DI cases and 4,974 assertions matched, with the same 10 skips. Removing additions in an isolated Rust build caused the original propagation test to fail in both OPcache modes.
- With release and debug PHP, 12,288 generated graphs and 4,096 reuse sequences matched the pinned source. The latter checked that definitions and containers were released. The [cached application](mvc-runtime/shop.php) matched across four cache phases and four backend sequences with Doctrine, Twig and SQLite.
- A local variant of the [subscriber controller](integration/di-subscriber-controller.php) tagged the kernel and kept the resolver and dispatcher public. Compilation propagated the tag to both services and left the unrelated page and service container untagged. All 12 generated cache files were byte-for-byte identical. Relocated caches served 720 requests across nine producer and consumer pairs, two PHP builds and both preload modes.
- A Rust program using the unpacked Cargo example matched the PHP implementation and both extension builds on all 4,096 combinations of starting tags, exclusions and deprecations in a four-service graph.

### Hot path measurements

Run the [benchmark](benchmarks/di-hot-path.php) with [the runner](tools/benchmark-json-controller.py) and `--container-hot-path --rounds 31 --iterations 4096`. Tag setup is outside the timer. Plain has no seed. Chain and reverse follow services in opposite registration orders. Cycle returns to the first service. Weak uses references that should leave the target untouched. Mixed alternates nested definitions in properties with references in method calls. Full compilation measures the complete compiler on public consumers of one service with no initial hot tag.

Medians use PHP 8.5.6 with OPcache on macOS arm64 and pinned PHP `42c5c3beed`. A second run of 21 rounds at 2,048 iterations also measured lower times than PHP in all 21 cases. The last column uses a separate 21-round comparison rotating pinned PHP, the previous extension `44564e8cc5` and this build.

| Case | PHP µs | Extension µs | Time saved vs PHP | Time saved vs previous |
| --- | ---: | ---: | ---: | ---: |
| plain 4 | 1.143 | 0.317 | 72.22% | 70.79% |
| chain 4 | 4.180 | 0.975 | 76.67% | 75.65% |
| reverse 4 | 4.110 | 0.965 | 76.53% | 76.17% |
| cycle 4 | 4.420 | 0.974 | 77.95% | 77.45% |
| weak 4 | 1.824 | 0.378 | 79.27% | 79.43% |
| mixed 4 | 5.683 | 1.048 | 81.56% | 81.31% |
| plain 64 | 11.885 | 0.889 | 92.52% | 92.48% |
| chain 64 | 64.893 | 9.695 | 85.06% | 84.59% |
| reverse 64 | 62.572 | 9.502 | 84.81% | 84.48% |
| cycle 64 | 65.355 | 9.497 | 85.47% | 85.24% |
| weak 64 | 12.598 | 0.970 | 92.30% | 92.33% |
| mixed 64 | 94.946 | 11.148 | 88.26% | 87.70% |
| plain 512 | 92.443 | 5.396 | 94.16% | 94.09% |
| chain 512 | 516.156 | 73.453 | 85.77% | 85.37% |
| reverse 512 | 499.307 | 71.901 | 85.60% | 85.22% |
| cycle 512 | 517.088 | 72.380 | 86.00% | 85.56% |
| weak 512 | 93.088 | 5.427 | 94.17% | 94.17% |
| mixed 512 | 758.963 | 90.255 | 88.11% | 87.35% |
| compile 4 | 1028.869 | 837.712 | 18.58% | 0.41% |
| compile 64 | 2651.532 | 1648.469 | 37.83% | 2.44% |
| compile 256 | 8721.000 | 5209.181 | 40.27% | -0.55% |

PHP-FPM used four persistent workers in rotating order. Each supplied 256 full compilations per size after eight warmups. The disabled worker used the new build with the propagation helper disabled. All workers loaded the pass in the same way, either during compilation, before starting the timer or through OPcache preload. Each request checked the initial loading state, source path, service IDs and construction of the last consumer.

| Pass loading | Consumers | PHP µs | Previous µs | Disabled µs | Extension µs | Saved vs previous | Saved vs disabled |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| autoload | 4 | 1125.5 | 934.7 | 933.2 | 930.8 | 0.42% | 0.26% |
| autoload | 64 | 3038.1 | 2081.2 | 2093.8 | 2073.9 | 0.35% | 0.95% |
| autoload | 256 | 9000.9 | 5725.6 | 5668.9 | 5638.6 | 1.52% | 0.53% |
| loaded | 4 | 1121.0 | 924.5 | 932.4 | 914.1 | 1.12% | 1.96% |
| loaded | 64 | 3056.3 | 2093.7 | 2075.9 | 2080.6 | 0.62% | -0.23% |
| loaded | 256 | 9063.5 | 5746.7 | 5707.1 | 5697.5 | 0.86% | 0.17% |
| preload | 4 | 1128.8 | 917.6 | 923.8 | 918.5 | -0.09% | 0.58% |
| preload | 64 | 3016.9 | 2087.9 | 2077.4 | 2082.4 | 0.26% | -0.24% |
| preload | 256 | 9107.4 | 5774.7 | 5768.4 | 5742.1 | 0.56% | 0.46% |

A separate four-consumer comparison rotated the startup order across four new sets of workers. These pooled medians cover 2,048 more compilations per build and loading mode.

| Pass loading | PHP µs | Previous µs | Disabled µs | Extension µs |
| --- | ---: | ---: | ---: | ---: |
| Autoload | 1131.5 | 936.8 | 930.9 | 929.8 |
| Loaded | 1125.6 | 929.6 | 934.1 | 923.5 |
| Preload | 1121.0 | 928.5 | 927.3 | 921.6 |

The 256-consumer CLI result took 0.55% longer than the previous build in the short comparison. In FPM the four-consumer result with preloading took 0.09% longer. With 64 consumers, two runs also took slightly longer than the build with the helper disabled. We repeated the comparisons with more compilations per process. The following table gives medians in µs. The CLI runs used 40 processes per build with 64 timed compilations each for four consumers and 24 processes with 16 timed compilations each for 256 consumers. Each process loaded the pass and warmed up eight times. FPM used another 1,024 compilations per build and loading mode for 64 consumers.

| Runtime | Consumers | PHP µs | Previous µs | Disabled µs | Extension µs |
| --- | ---: | ---: | ---: | ---: | ---: |
| CLI | 4 | 837.5 | 577.3 | 579.8 | 578.1 |
| CLI | 256 | 8793.0 | 5338.4 | 5310.2 | 5293.4 |
| FPM loaded | 64 | 3040.7 | 2091.9 | 2089.3 | 2069.0 |
| FPM preload | 64 | 3051.3 | 2107.5 | 2097.0 | 2084.5 |

The small CLI run took 0.15% longer than the previous build and the larger one took 0.84% less time. Approximate 95% bootstrap intervals for time saved were -1.28% to 1.42% and -0.03% to 1.91%, respectively. Each estimate resampled the paired process rounds 5,000 times and compared the medians. Both intervals include zero. The repeat FPM comparison for four consumers measured 0.65% to 0.75% less time than the previous build. The isolated pass improved consistently. The incremental effect on full compilation varied with the run.

The isolated pass on untagged definitions below used 128 measured requests per worker and size, each timing 64 calls after warmup. Requests using a cached container skip this pass.

| OPcache | Consumers | PHP µs | Previous µs | Disabled µs | Extension µs | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| normal | 4 | 1.375 | 1.359 | 1.481 | 0.312 | 77.01% |
| normal | 64 | 12.156 | 12.082 | 13.192 | 0.893 | 92.61% |
| normal | 256 | 46.404 | 46.721 | 50.655 | 2.815 | 93.98% |
| preload | 4 | 1.359 | 1.360 | 1.492 | 0.309 | 77.27% |
| preload | 64 | 12.216 | 12.117 | 13.381 | 0.895 | 92.61% |
| preload | 256 | 46.668 | 46.896 | 50.869 | 2.823 | 93.98% |

## Subscriber registration

[RegisterServiceSubscribersPass](../src/Symfony/Component/DependencyInjection/Compiler/RegisterServiceSubscribersPass.php) builds the service map before [subscriber resolution](#service-subscriber-resolution). The [Rust traversal](src/dependency_injection.rs) skips ordinary definition trees with no work. It keeps the last visited root ID and respects exclusions. For a definition PHP has already processed, it still looks for tags in nested definitions. Unknown wrappers, subclasses with observable setters and changes to a factory that need a PHP call keep the original traversal.

The [type checker](src/dependency_injection/subscriber_registration.rs) accepts an optional leading question mark and qualified names joined by either unions or intersections. It shares the byte rules and name conversion with [autowiring](src/dependency_injection/autowiring.rs). PHP keeps the order of tags, reflection, calls to `getSubscribedServices()`, alias lookups, attributes, errors and construction of typed references and locators. The converted name is only used if the matching alias or service exists.

The [bridge](src/zend_bridge.c) lets the original PHP call sites bind their functions first. A namespaced override, a previous PCRE error or custom limits can keep the operation in PHP. The type checker returns control to PHP for line endings, inputs over 512 bytes and long chains. PHP also handles names over 4,096 bytes. Applications need no changes to subscriber classes.

### Registration checks

- The [boundary tests](tests/SubscriberRegistrationTest.php) exercise optional types, duplicate keys, callback changes to aliases, nested subscribers, binary names and recycling the pass after an exception. The [integration script](integration/di-subscriber-registration.php) defines functions before or after the first use and checks the resulting service maps.
- The complete DI suite matched across both backends and both OPcache modes with 2,247 tests, 4,974 assertions and 10 unchanged skips. An isolated build that rejected optional types caused ten errors and one failure in that suite. It also failed the integration check for the optional price.
- Release and debug PHP matched the reference on 12,288 graphs and 4,096 reuse sequences with weak references to the builders and definitions. Direct comparisons checked 262,144 byte strings for name conversion. The type helper answered 258,064 of these and returned 4,080 to PCRE. All native results agreed with PHP. The Doctrine, Twig and SQLite controller matched through four cache phases and four backend sequences.
- An independent Rust program used the unpacked Cargo package. Its results for 4,096 combinations of subscriber types and named aliases matched the actual references or errors from PHP and both extension builds.

### Registration measurements

Run [the benchmark](benchmarks/di-subscriber-registration.php) through [the runner](tools/benchmark-json-controller.py) with `--container-subscriber-registration --rounds 31 --iterations 4096`. Each measured pass uses a fresh builder prepared before the timer. Plain has no subscribers. Single uses one class, compound uses optional and combined types, named uses four string keys and attributes uses two `SubscribedService` objects. Mixed tags one in four definitions. Full compilation uses public consumers of a shared service without subscribers. It measures all the compiler passes together.

Medians use PHP 8.5.6 with OPcache on macOS arm64 and pinned PHP `42c5c3beed`. A second run of 21 rounds at 2,048 iterations also measured lower times than PHP in all 21 cases. The last column uses a separate 21-round comparison rotating pinned PHP, the previous extension `5377599ce6` and this build.

| Case | PHP µs | Extension µs | Time saved vs PHP | Time saved vs previous |
| --- | ---: | ---: | ---: | ---: |
| plain 4 | 3.622 | 0.497 | 86.27% | 84.70% |
| single 4 | 52.980 | 45.091 | 14.89% | 2.58% |
| compound 4 | 54.852 | 43.826 | 20.10% | 5.32% |
| named 4 | 69.316 | 54.464 | 21.43% | 5.34% |
| attributes 4 | 53.169 | 43.137 | 18.87% | 6.03% |
| mixed 4 | 28.700 | 22.349 | 22.13% | 7.55% |
| plain 32 | 22.301 | 1.924 | 91.37% | 91.26% |
| single 32 | 254.070 | 189.789 | 25.30% | 9.21% |
| compound 32 | 344.858 | 263.366 | 23.63% | 6.69% |
| named 32 | 475.471 | 353.130 | 25.73% | 7.38% |
| attributes 32 | 349.647 | 251.862 | 27.97% | 6.77% |
| mixed 32 | 146.941 | 103.721 | 29.41% | 16.68% |
| plain 128 | 85.891 | 6.984 | 91.87% | 91.80% |
| single 128 | 977.745 | 716.094 | 26.76% | 7.11% |
| compound 128 | 1331.187 | 1035.765 | 22.19% | 5.14% |
| named 128 | 1844.750 | 1349.406 | 26.85% | 6.22% |
| attributes 128 | 1330.036 | 963.630 | 27.55% | 8.06% |
| mixed 128 | 528.135 | 368.906 | 30.15% | 15.88% |
| compile 4 | 1038.631 | 836.908 | 19.42% | -1.38% |
| compile 64 | 2703.271 | 1734.854 | 35.82% | 3.59% |
| compile 256 | 8816.000 | 5276.847 | 40.14% | 4.42% |

PHP-FPM used four persistent workers in rotating order. Each supplied 256 full compilations per size after eight warmups. The disabled worker used the new build with the type, name and traversal helpers disabled. All workers loaded the pass in the same way, either during compilation, before starting the timer or through OPcache preload. Each request checked the initial loading state, source path, service IDs and construction of the last consumer.

| Pass loading | Consumers | PHP µs | Previous µs | Disabled µs | Extension µs | Saved vs previous | Saved vs disabled |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| autoload | 4 | 1177.0 | 991.2 | 977.9 | 972.5 | 1.88% | 0.55% |
| autoload | 64 | 3117.3 | 2172.7 | 2172.1 | 2136.0 | 1.69% | 1.66% |
| autoload | 256 | 9146.8 | 5985.1 | 5950.2 | 5818.1 | 2.79% | 2.22% |
| loaded | 4 | 1121.1 | 935.8 | 938.1 | 924.6 | 1.20% | 1.45% |
| loaded | 64 | 3107.7 | 2176.6 | 2198.5 | 2121.1 | 2.55% | 3.52% |
| loaded | 256 | 9099.4 | 5964.0 | 5975.5 | 5758.4 | 3.45% | 3.63% |
| preload | 4 | 1120.6 | 931.5 | 932.9 | 914.8 | 1.79% | 1.95% |
| preload | 64 | 3051.8 | 2158.0 | 2149.8 | 2108.9 | 2.28% | 1.90% |
| preload | 256 | 9085.3 | 5956.4 | 5950.9 | 5776.3 | 3.02% | 2.93% |

A separate four-consumer comparison rotated the startup order across four new sets of workers. These pooled medians cover 2,048 more compilations per build and loading mode.

| Pass loading | PHP µs | Previous µs | Disabled µs | Extension µs |
| --- | ---: | ---: | ---: | ---: |
| Autoload | 1135.9 | 951.8 | 950.0 | 941.4 |
| Loaded | 1117.6 | 934.0 | 935.5 | 924.8 |
| Preload | 1111.3 | 930.8 | 924.6 | 923.5 |

The short CLI comparison for four consumers took 1.38% longer than the previous build. A separate run rotated four builds across 40 processes each, timing 64 compilations per process after eight warmups with the pass already loaded. Median times per compilation were 837.00 µs for PHP, 591.61 µs for the previous build, 585.83 µs with the helpers disabled and 574.18 µs with them enabled. The pooled FPM medians improved by 0.78% to 1.09% over the previous build. Differences this small varied between workers.

The isolated pass on untagged definitions below used 128 measured requests per worker and size, each timing 64 calls after warmup. Requests using a cached container skip this pass.

| OPcache | Consumers | PHP µs | Previous µs | Disabled µs | Extension µs | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| normal | 4 | 4.767 | 4.836 | 5.178 | 0.524 | 89.16% |
| normal | 64 | 53.453 | 54.195 | 57.965 | 4.229 | 92.20% |
| normal | 256 | 208.199 | 209.615 | 226.281 | 16.069 | 92.33% |
| preload | 4 | 4.779 | 4.722 | 5.193 | 0.518 | 89.04% |
| preload | 64 | 53.784 | 53.095 | 58.246 | 4.210 | 92.07% |
| preload | 256 | 209.341 | 206.327 | 226.779 | 16.071 | 92.21% |

## Service subscriber resolution

[ResolveServiceSubscribersPass](../src/Symfony/Component/DependencyInjection/Compiler/ResolveServiceSubscribersPass.php) replaces container references with the local service locator. PHP enters each definition with a fresh scope, reads the first locator ID, removes the tag and restores the surrounding scope on exit.

The [Rust selector](src/dependency_injection/service_subscribers.rs) matches the two interface names by bytes, including case. An empty locator or the string `0` leaves all references alone. For ordinary definitions the [adapter](src/dependency_injection.rs) collects keys in order for constructor arguments, properties and method arguments. It preserves string keys, negative indices, gaps and duplicate occurrences. PHP allocates a fresh reference with the default behavior at every selected key. A graph with no subscriber work can return the last visited root key directly, while still respecting excluded roots and checking nested definitions for locator tags.

The selector discards an incomplete plan before PHP writes any field. Custom getters, nested arrays under an active locator, changed factories, configurators and unknown wrappers keep the recursive PHP traversal. Releasing a typed reference can destroy an attribute object which adds a later property. A WeakMap value can similarly add a method call when its key is released. The [Zend bridge](src/zend_bridge.c) declines to plan active fields containing typed references, objects with materialized properties or weakly referenced objects. This allows PHP to read each field after the preceding setter runs.

### Subscriber compatibility checks

- The [additional tests](tests/ServiceSubscribersTest.php) cover the two destructor cases, false locators, repeated keys, nested scopes, method calls, exclusion and reuse after an exception. The [integration script](integration/di-service-subscribers.php) exercises constructor arguments, method arguments and a callback that populates a property during conversion.
- All 2,247 original DI cases and 4,974 assertions matched, including the same 10 skips, with and without preloading. An isolated Rust build that ignored matching references caused 11 errors in the original tests and failed the integration script.
- On release and debug PHP, 12,288 generated graphs matched the pinned implementation across two passes per graph. A further 4,096 sequences compared object lifetimes, exceptions, later writes and state after reusing the pass. The cached Doctrine, Twig and SQLite controller matched through four cache phases and four backend sequences.
- The [subscriber controller](integration/di-subscriber-controller.php) uses a real service locator. It verifies lazy creation, shared identity, optional and undeclared services, routing and reset. The integration runner exchanges relocated caches between PHP and the extension in four combinations, with 20 requests per combination. Local checks also included the pinned source as producer and consumer. All 720 requests passed across the nine combinations, two PHP builds and both preload settings.
- A separate Rust program using the unpacked Cargo library matched the reference and both PHP extension builds on 4,096 locator and argument combinations.

### Service subscriber measurements

Run [the benchmark](benchmarks/di-service-subscribers.php) through [the runner](tools/benchmark-json-controller.py) with `--container-service-subscribers --rounds 31 --iterations 4096`. The benchmark restores tags and input references outside each timed call. Plain leaves every definition untagged. Constructor, properties and methods place the reference in one field. Mixed tags one definition in four. Scoped places an untagged inner definition next to a reference in the outer subscriber. Full compilation uses public consumers of a public source and includes all previously ported passes.

Medians use PHP 8.5.6 with OPcache on macOS arm64 and pinned PHP `42c5c3beed`. A second run of 21 rounds at 2,048 iterations measured lower times than PHP in all 21 cases. The last column uses a separate 21-round comparison rotating pinned PHP, the previous extension `fbadada88d` and this build.

| Case | PHP µs | Extension µs | Time saved vs PHP | Time saved vs previous |
| --- | ---: | ---: | ---: | ---: |
| plain 4 | 3.762 | 0.473 | 87.44% | 87.26% |
| constructor 4 | 4.465 | 3.138 | 29.70% | 30.56% |
| properties 4 | 4.558 | 3.197 | 29.87% | 30.07% |
| methods 4 | 5.987 | 3.740 | 37.54% | 33.80% |
| mixed 4 | 4.006 | 1.968 | 50.88% | 50.81% |
| scoped 4 | 7.232 | 5.853 | 19.06% | 18.95% |
| plain 64 | 48.227 | 4.415 | 90.85% | 90.87% |
| constructor 64 | 59.185 | 41.149 | 30.47% | 31.85% |
| properties 64 | 60.547 | 42.163 | 30.36% | 30.79% |
| methods 64 | 83.888 | 50.396 | 39.92% | 35.60% |
| mixed 64 | 51.819 | 23.030 | 55.56% | 55.15% |
| scoped 64 | 102.497 | 84.705 | 17.36% | 16.99% |
| plain 512 | 376.956 | 33.947 | 90.99% | 91.11% |
| constructor 512 | 469.177 | 324.644 | 30.81% | 31.21% |
| properties 512 | 478.777 | 332.293 | 30.60% | 29.84% |
| methods 512 | 659.481 | 406.443 | 38.37% | 33.87% |
| mixed 512 | 408.643 | 181.910 | 55.48% | 54.58% |
| scoped 512 | 822.552 | 673.281 | 18.15% | 15.52% |
| compile 4 | 1018.213 | 853.264 | 16.20% | -0.94% |
| compile 64 | 2621.104 | 1766.240 | 32.61% | 2.40% |
| compile 256 | 8780.375 | 5505.250 | 37.30% | 2.99% |

PHP-FPM used four persistent workers in rotating order. Each supplied 256 full compilations per size after eight warmups. The disabled worker used the new build with the subscriber helper disabled. All workers loaded the pass in the same way, either during compilation, before starting the timer or through OPcache preload. Each request checked the initial loading state, source path, service IDs and construction of the last consumer.

| Pass loading | Consumers | PHP µs | Previous µs | Disabled µs | Extension µs | Saved vs previous | Saved vs disabled |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| autoload | 4 | 1116.2 | 941.9 | 926.0 | 924.2 | 1.88% | 0.20% |
| autoload | 64 | 3079.5 | 2214.7 | 2224.4 | 2164.2 | 2.28% | 2.71% |
| autoload | 256 | 9092.5 | 6130.5 | 6140.6 | 5940.3 | 3.10% | 3.26% |
| loaded | 4 | 1121.4 | 947.4 | 935.5 | 931.9 | 1.63% | 0.38% |
| loaded | 64 | 3038.9 | 2211.8 | 2209.8 | 2148.3 | 2.87% | 2.78% |
| loaded | 256 | 8995.9 | 6053.6 | 6078.9 | 5859.3 | 3.21% | 3.61% |
| preload | 4 | 1116.4 | 934.7 | 939.7 | 924.9 | 1.05% | 1.58% |
| preload | 64 | 3026.7 | 2196.4 | 2181.3 | 2142.4 | 2.46% | 1.78% |
| preload | 256 | 9033.5 | 6115.1 | 6118.8 | 5891.6 | 3.66% | 3.71% |

A separate four-consumer comparison rotated the startup order across four new sets of workers. These pooled medians cover 2,048 more compilations per build and loading mode.

| Pass loading | PHP µs | Previous µs | Disabled µs | Extension µs |
| --- | ---: | ---: | ---: | ---: |
| Autoload | 1121.8 | 947.3 | 944.6 | 937.0 |
| Loaded | 1114.1 | 935.8 | 934.3 | 928.8 |
| Preload | 1121.3 | 940.2 | 938.8 | 929.3 |

The CLI comparison with the previous extension first showed a 0.94% increase for four consumers. A separate comparison rotated four backends across 40 fresh processes each. Each process loaded the pass before timing and measured 64 compilations after eight warmups. Median times were 833.16 µs for pinned PHP, 588.63 µs for the previous extension, 591.44 µs with the helper disabled and 580.31 µs for this build. The sign changed between CLI comparisons, so the incremental gain for this small workload is uncertain.

The isolated pass on untagged definitions below used 128 measured requests per worker and size, each timing 64 calls after warmup. Requests using a cached container skip this pass.

| OPcache | Consumers | PHP µs | Previous µs | Disabled µs | Extension µs | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| normal | 4 | 4.307 | 4.291 | 5.000 | 0.507 | 88.20% |
| normal | 64 | 48.200 | 47.981 | 55.954 | 4.269 | 91.10% |
| normal | 256 | 186.029 | 185.780 | 217.492 | 16.380 | 91.18% |
| preload | 4 | 4.354 | 4.299 | 5.037 | 0.512 | 88.10% |
| preload | 64 | 48.434 | 47.961 | 56.137 | 4.261 | 91.11% |
| preload | 256 | 186.224 | 186.133 | 218.442 | 16.492 | 91.14% |

## Service inlining

[InlineServiceDefinitionsPass](../src/Symfony/Component/DependencyInjection/Compiler/InlineServiceDefinitionsPass.php) replaces references with eligible definitions. [Rust](src/dependency_injection/inline_services.rs) reads the incoming edges in order. Weak and lazy edges stop the scan at the first such use. A shared service needs a single consumer, which can have several edges to the service. Repeated uses prevent inlining when the service factory itself belongs to another service. PHP looks up that consumer in the current container and checks whether it is shared and eager.

The [adapter](src/dependency_injection.rs) returns a single source ID for the common case of one incoming edge. Longer plans carry connections in visit order and can ask for another review after graph analysis. PHP applies the connections and handles logging, removals, cloning, recursion errors and the special treatment of `.autowire_inline.` services. Custom getters, observers and unfamiliar layouts keep the corresponding PHP calls. A clone whose recursive fields are all empty can return immediately.

When there are no pending removals, Rust can prove that a round will leave an ordinary graph unchanged. It examines only selected consumers and skips argument wrappers that this pass cannot inline. It remembers rejected targets by definition table slot for this scan only. PHP preserves the last visited ID and binds the prefix check at its original call site. A possible replacement or any uncertain result sends the round back to the PHP visitor.

### Service inlining checks

[Additional tests](tests/InlineServicesTest.php) cover repeated edges, service factories, nested clones, wrapper arguments, deferred consumers, mutations during logging and cleanup after cycles. [Integration checks](integration/di-inline-services.php) exercise normal and namespaced prefix checks. An isolated Rust build that rejected all shared targets triggered 32 failures in the unchanged DI suite and failed the integration check.

- All 2,247 DI cases and 4,974 assertions matched with and without preloading, including the same 10 skips. The cached Doctrine, Twig and SQLite controller matched in four cache phases and four backend sequences.
- Release and debug PHP matched the reference on 12,288 generated graphs and 4,096 pass reuse scenarios. The latter compared log entries, identities, exception paths, transient state and the lifetime of references after processing a fresh container.
- A separate program linked to the unpacked Cargo library reproduced the choice of keeping a reference, sharing a definition or cloning it, and whether the target remained registered. All 4,096 configurations matched both PHP builds.

### Service inlining measurements

Run [the benchmark](benchmarks/di-inline-services.php) through [the runner](tools/benchmark-json-controller.py) with `--container-inline-services --rounds 31 --iterations 4096`. The first six cases at each size use a prepared graph. Public, lazy and weak keep one target per consumer. Shared reuses each private definition. Cloned creates a new instance of each non-shared definition. Multiple gives all consumers the same private target. The compile rows time fresh containers with a public source and public consumers and include all previously ported passes.

An early run with 512 cloned services took 3.07% longer than pinned PHP. Returning the single owner directly and skipping the recursive walk for empty clones brought the same pilot 26.99% below PHP. The table gives the longer runs.

Medians use PHP 8.5.6 with OPcache on macOS arm64 and pinned PHP `42c5c3beed`. A second run of 21 rounds at 2,048 iterations also measured lower times in all 21 cases. The last column uses a separate 21-round comparison rotating pinned PHP, the previous extension `2a324fd780` and this build.

| Case | PHP µs | Extension µs | Time saved vs PHP | Time saved vs previous |
| --- | ---: | ---: | ---: | ---: |
| public 4 | 5.519 | 0.806 | 85.40% | 85.02% |
| lazy 4 | 5.083 | 0.791 | 84.43% | 84.25% |
| shared 4 | 9.152 | 7.983 | 12.77% | 6.57% |
| cloned 4 | 11.348 | 8.618 | 24.06% | 18.66% |
| multiple 4 | 5.099 | 0.865 | 83.04% | 82.80% |
| weak 4 | 6.162 | 0.993 | 83.88% | 83.53% |
| public 64 | 84.758 | 7.475 | 91.18% | 90.95% |
| lazy 64 | 77.513 | 7.612 | 90.18% | 90.24% |
| shared 64 | 140.456 | 117.245 | 16.53% | 9.89% |
| cloned 64 | 175.397 | 128.657 | 26.65% | 21.88% |
| multiple 64 | 68.311 | 6.722 | 90.16% | 89.95% |
| weak 64 | 95.631 | 10.910 | 88.59% | 88.26% |
| public 512 | 673.309 | 50.638 | 92.48% | 92.37% |
| lazy 512 | 624.530 | 50.094 | 91.98% | 91.66% |
| shared 512 | 1132.746 | 948.036 | 16.31% | 8.78% |
| cloned 512 | 1429.370 | 1042.329 | 27.08% | 22.87% |
| multiple 512 | 547.128 | 53.557 | 90.21% | 90.30% |
| weak 512 | 768.658 | 80.522 | 89.52% | 89.35% |
| compile 4 | 805.234 | 624.679 | 22.42% | 1.00% |
| compile 64 | 2617.604 | 1783.583 | 31.86% | 3.33% |
| compile 256 | 8539.444 | 5607.500 | 34.33% | 4.36% |

PHP-FPM used four persistent workers in rotating order. Each supplied 256 full compilations per size after eight warmups. The disabled worker used the new build with all three inlining helpers disabled. All workers loaded the pass in the same way, either during compilation, before starting the timer or through OPcache preload. Each request checked the initial loading state, source path, service IDs and construction of the last consumer.

| Pass loading | Consumers | PHP µs | Previous µs | Disabled µs | Extension µs | Saved vs previous | Saved vs disabled |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| autoload | 4 | 1088.8 | 910.6 | 909.6 | 902.0 | 0.95% | 0.83% |
| autoload | 64 | 2887.1 | 2158.2 | 2136.6 | 2095.5 | 2.91% | 1.93% |
| autoload | 256 | 8663.2 | 6054.6 | 6058.8 | 5827.2 | 3.76% | 3.82% |
| loaded | 4 | 1062.8 | 897.4 | 889.4 | 896.5 | 0.10% | -0.80% |
| loaded | 64 | 2913.0 | 2146.5 | 2142.1 | 2099.5 | 2.19% | 1.99% |
| loaded | 256 | 8726.2 | 6095.2 | 6108.2 | 5870.8 | 3.68% | 3.89% |
| preload | 4 | 1067.9 | 895.7 | 896.4 | 895.9 | -0.02% | 0.06% |
| preload | 64 | 2914.2 | 2171.4 | 2139.9 | 2117.9 | 2.46% | 1.03% |
| preload | 256 | 9923.8 | 6522.2 | 6607.0 | 6241.6 | 4.30% | 5.53% |

A separate four-consumer comparison rotated the startup order across four new sets of workers. These pooled medians cover 2,048 more compilations per build and loading mode.

| Pass loading | PHP µs | Previous µs | Disabled µs | Extension µs |
| --- | ---: | ---: | ---: | ---: |
| Autoload | 1187.6 | 1019.1 | 1004.0 | 1008.1 |
| Loaded | 1162.8 | 985.5 | 983.8 | 987.8 |
| Preload | 1122.4 | 958.0 | 950.2 | 951.2 |

The first four-consumer run with the pass already loaded was 0.80% slower than the disabled control. With preload it was 0.02% slower than the previous extension. Repeating the comparison in separate workers showed small changes in both directions. These figures do not establish a consistent gain over the previous extension for four consumers. Full compilation stayed faster than pinned PHP in each loading mode.

For the isolated pass below, each graph had one public source. The measurement used 128 measured requests per worker and size, each timing 64 calls after warmup. Requests using a cached container skip this pass.

| OPcache | Consumers | PHP µs | Previous µs | Disabled µs | Extension µs | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| normal | 4 | 4.389 | 4.356 | 4.454 | 0.703 | 83.87% |
| normal | 64 | 60.411 | 60.223 | 60.678 | 4.882 | 91.89% |
| normal | 256 | 242.105 | 240.010 | 242.529 | 19.053 | 92.06% |
| preload | 4 | 4.336 | 4.300 | 4.433 | 0.698 | 83.78% |
| preload | 64 | 60.716 | 60.140 | 61.276 | 4.954 | 91.76% |
| preload | 256 | 241.041 | 240.245 | 242.585 | 18.969 | 92.10% |

## Required service references

[CheckExceptionOnInvalidReferenceBehaviorPass](../src/Symfony/Component/DependencyInjection/Compiler/CheckExceptionOnInvalidReferenceBehaviorPass.php) checks each required reference after PHP has recorded and removed the service locator context tags. [Rust](src/dependency_injection/required_references.rs) skips lookups for behavior codes above 1. Codes 0 and 1 and smaller integers need a definition, an alias or an entry in the parent container.

The [scanner](src/dependency_injection.rs) borrows an ordinary builder's current definition and alias tables. A successful whole traversal returns the last non-excluded root key or leaves the current ID unchanged when there is no such key. On a mixed graph, the original visitor can still ask Rust to check each eligible definition. A missing key in both maps hands control back to PHP for the parent container lookup, source attribution through incoming edges, service locators and autowiring messages. The same fallback covers overridden methods, observers, setters with side effects, nested values beyond depth 48 and scans exceeding 65,536 visits per definition.

PHP obtains candidate names once. After both namespaced functions have run at their original call sites, the [bridge](src/zend_bridge.c) can ask Rust to match the list if both functions are built in. The matcher keeps the original order and duplicates. It skips empty names, IDs starting with a dot and the current service. A byte substring always qualifies. Other candidates must have edit distance at most one third of the missing ID's byte length. The matcher trims common prefixes and suffixes, reuses a single row and visits only cells within that distance of the diagonal. PHP constructs and throws the original exception.

### Reference validation

[Additional tests](tests/RequiredReferencesTest.php) cover numeric keys, custom builders, services stored only in the parent, hidden consumers, ordered suggestions, locator cleanup and autowiring callbacks. [Integration checks](integration/di-required-references.php) install custom distance and substring functions before the first diagnostic or after 64 calls. An isolated build that incorrectly accepted behavior 1 without a lookup triggered five failures in the untouched DI suite and failed the integration check.

- All 2,247 DI cases and 4,974 assertions matched with and without preloading, including the same 10 skips. The cached Doctrine, Twig and SQLite controller matched in four cache phases and four backend sequences.
- On release and debug PHP, 12,288 generated graphs matched pinned PHP over two runs per graph. The checks compared callback traces, object sharing, reference behaviors, exception data and pass state. Another 4,096 sequences exercised object collection and reuse after errors.
- Rust checked 65,025 pairs of short byte strings against a full distance matrix. Both PHP builds compared 131,072 candidate IDs in 8,192 lists with the PHP functions. The 73,497 matches had identical order, including binary data and repeated names.
- A separate program linked to the extracted Cargo package reproduced the validity decisions and suggestions of both PHP builds in 4,096 cases.

### Required reference measurements

Run [the benchmark](benchmarks/di-required-references.php) through [the runner](tools/benchmark-json-controller.py) with `--container-required-references --rounds 31 --iterations 4096`. The direct and alias cases resolve each consumer's reference. Optional uses absent services, nested adds argument arrays, mixed appends a custom reference and missing checks the exception and suggested ID. Compile times a fresh container with public consumers of a shared service.

Medians use PHP 8.5.6 with OPcache on macOS arm64 and pinned PHP `42c5c3beed`. A second run of 21 rounds at 2,048 iterations also measured lower times in all 21 cases. The last column uses a separate 21-round comparison rotating pinned PHP, the previous extension `c0244fb8e4` and this build.

| Case | PHP µs | Extension µs | Time saved vs PHP | Time saved vs previous |
| --- | ---: | ---: | ---: | ---: |
| direct 4 | 4.600 | 0.588 | 87.23% | 86.68% |
| alias 4 | 4.610 | 0.588 | 87.25% | 86.79% |
| optional 4 | 4.310 | 0.571 | 86.76% | 86.23% |
| nested 4 | 5.330 | 0.620 | 88.36% | 87.90% |
| mixed 4 | 5.440 | 2.603 | 52.15% | 49.33% |
| missing 4 | 12.261 | 8.958 | 26.94% | 21.37% |
| direct 64 | 48.950 | 4.293 | 91.23% | 90.96% |
| alias 64 | 50.449 | 4.216 | 91.64% | 91.19% |
| optional 64 | 45.440 | 3.991 | 91.22% | 90.84% |
| nested 64 | 60.381 | 5.055 | 91.63% | 91.29% |
| mixed 64 | 49.905 | 16.253 | 67.43% | 66.04% |
| missing 64 | 68.209 | 22.778 | 66.61% | 66.86% |
| direct 512 | 381.112 | 30.198 | 92.08% | 91.68% |
| alias 512 | 384.885 | 31.195 | 91.89% | 91.65% |
| optional 512 | 350.101 | 29.385 | 91.61% | 91.25% |
| nested 512 | 473.858 | 36.520 | 92.29% | 92.06% |
| mixed 512 | 378.768 | 114.350 | 69.81% | 68.03% |
| missing 512 | 512.965 | 142.319 | 72.26% | 70.99% |
| compile 4 | 895.392 | 672.527 | 24.89% | 1.21% |
| compile 64 | 2698.260 | 1903.573 | 29.45% | 0.80% |
| compile 256 | 8715.181 | 5986.319 | 31.31% | 2.32% |

PHP-FPM used four persistent workers in rotating order. Each supplied 256 full compilations per size after eight warmups. The disabled worker used the new build with both helpers disabled. All workers loaded the pass in the same way, either during compilation, before starting the timer or through OPcache preload. Each request checked the initial loading state, source path, service IDs and construction of the last consumer.

| Pass loading | Consumers | PHP µs | Previous µs | Disabled µs | Extension µs | Saved vs previous | Saved vs disabled |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| autoload | 4 | 1117.6 | 951.4 | 948.5 | 932.1 | 2.03% | 1.73% |
| autoload | 64 | 3084.3 | 2319.5 | 2329.1 | 2293.8 | 1.11% | 1.52% |
| autoload | 256 | 9002.0 | 6449.1 | 6456.8 | 6297.5 | 2.35% | 2.47% |
| loaded | 4 | 1207.8 | 1040.3 | 1019.9 | 1015.7 | 2.36% | 0.41% |
| loaded | 64 | 3167.8 | 2422.2 | 2440.3 | 2376.8 | 1.87% | 2.60% |
| loaded | 256 | 9549.5 | 6792.3 | 6758.3 | 6748.9 | 0.64% | 0.14% |
| preload | 4 | 1230.8 | 1046.8 | 1049.6 | 1042.6 | 0.40% | 0.67% |
| preload | 64 | 3174.9 | 2416.6 | 2424.9 | 2391.4 | 1.05% | 1.38% |
| preload | 256 | 9179.6 | 6651.9 | 6680.6 | 6471.1 | 2.72% | 3.14% |

A separate four-consumer comparison rotated the startup order across four new sets of workers. These pooled medians cover 2,048 more compilations per build and loading mode.

| Pass loading | PHP µs | Previous µs | Disabled µs | Extension µs |
| --- | ---: | ---: | ---: | ---: |
| Autoload | 1172.0 | 1004.2 | 999.8 | 995.5 |
| Loaded | 1138.0 | 971.2 | 962.4 | 962.2 |
| Preload | 1159.4 | 986.1 | 976.4 | 978.4 |

The first five-round CLI pilot during validation took 1.08% longer than the previous build with 64 consumers. The separate 21-round run saved 0.80% in that case. With preload the repeated four-consumer compilation took 2.0 µs longer than the disabled worker and 7.8 µs less than the previous build. This small difference varied across worker sets. The isolated pass below used 128 measured requests per worker and size, each timing 64 calls after warmup. Requests using a cached container skip this pass.

| OPcache | Consumers | PHP µs | Previous µs | Disabled µs | Extension µs | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| normal | 4 | 4.519 | 4.312 | 4.754 | 0.579 | 86.56% |
| normal | 64 | 48.989 | 47.050 | 52.213 | 4.077 | 91.33% |
| normal | 256 | 190.184 | 182.802 | 203.900 | 15.375 | 91.59% |
| preload | 4 | 4.506 | 4.289 | 4.728 | 0.579 | 86.49% |
| preload | 64 | 48.895 | 46.921 | 52.237 | 4.065 | 91.34% |
| preload | 256 | 189.706 | 182.464 | 203.166 | 15.296 | 91.62% |

## Alias replacement

[ReplaceAliasByActualDefinitionPass](../src/Symfony/Component/DependencyInjection/Compiler/ReplaceAliasByActualDefinitionPass.php) promotes the first eligible alias of a private service. [Rust](src/dependency_injection/alias_replacement.rs) puts ordinary aliases ahead of deprecated ones and preserves registration order within each group. If the order is already correct, the caller shares the original table. PHP updates the definition, rewrites other aliases and preserves visibility and deprecation metadata. An overridden getter or a custom sorter can still inspect the entire list.

When no services were renamed, the [definition scan](src/dependency_injection.rs) can skip the whole traversal and return the last visited root ID. Excluded roots leave the current ID alone. With pending replacements the scan checks one definition at a time, including weak references. It inspects arguments, properties, method calls, factories and configurators, stopping beyond depth 48 or 65,536 visited values per definition. A method list that needs normalization, custom objects or execution hooks retain the PHP path.

In a dense argument table Rust locates one matching reference and returns its key, old and new IDs, invalid behavior and next position. PHP constructs a fresh reference, logs the change and writes the result. The next scan uses the original input table and reads live objects again because the logger can change a later reference. A sparse table, nested argument or PHP reference can hand control back to PHP without repeating an earlier log entry.

### Alias validation

[Additional tests](tests/AliasReplacementTest.php) cover duplicate targets, weak and typed references, inline definitions, callable arguments, excluded roots and a logger that changes a later reference. [Integration checks](integration/di-alias-replacement.php) install a namespaced sorter before and after the first call and exercise the native cursor directly. The Rust partition test compares all 6,561 arrangements of eight ordinary, deprecated or vacant slots with a stable sort.

On release and debug PHP, 12,288 generated graphs matched pinned PHP with and without preloading. Checks included service IDs, shared objects, argument types, compiler logs, exceptions and pass state. A further 4,096 sequences tested pass reuse, collection and callbacks that throw or change later references. Returning the old ID in an isolated build triggered an error and a failure in the original DI suite and failed the new integration check. The unmodified implementation matched all 2,247 DI cases and 4,974 assertions, including 10 existing skips.

### Alias measurements

Run [the benchmark](benchmarks/di-alias-replacement.php) through [the runner](tools/benchmark-json-controller.py) with `--container-alias-replacement --rounds 31 --iterations 4096`. The idle case visits unchanged definitions. Public aliases point at one public target. Priority alternates deprecated and ordinary aliases. Single and nested add one changed reference among unchanged services. Many replaces named arguments of a single consumer. Each timed replacement starts with the private service and original references restored. Compile measures a fresh container with public consumers of a shared service.

The first two columns of timings are medians on macOS arm64 with PHP 8.5.6 and OPcache, comparing pinned PHP `42c5c3beed` with the extension. All 21 medians also improved over PHP in a second run of 21 rounds with 2,048 iterations. The final column comes from a separate 21-round comparison rotating PHP, the previous extension `6dbbf3d44a` and this build.

| Case | PHP µs | Extension µs | Time saved vs PHP | Time saved vs previous |
| --- | ---: | ---: | ---: | ---: |
| idle 4 | 4.109 | 0.573 | 86.06% | 85.76% |
| public 4 | 1.942 | 0.683 | 64.86% | 63.94% |
| priority 4 | 2.151 | 0.815 | 62.09% | 61.18% |
| single 4 | 6.609 | 3.364 | 49.11% | 47.18% |
| many 4 | 5.718 | 3.806 | 33.44% | 25.58% |
| nested 4 | 6.736 | 3.580 | 46.86% | 46.93% |
| idle 64 | 44.199 | 3.415 | 92.27% | 92.40% |
| public 64 | 16.428 | 4.391 | 73.27% | 73.23% |
| priority 64 | 26.866 | 5.390 | 79.94% | 79.85% |
| single 64 | 47.121 | 13.292 | 71.79% | 71.59% |
| many 64 | 41.807 | 24.598 | 41.16% | 23.41% |
| nested 64 | 47.898 | 13.856 | 71.07% | 71.10% |
| idle 512 | 346.772 | 24.643 | 92.89% | 92.84% |
| public 512 | 209.607 | 32.023 | 84.72% | 84.64% |
| priority 512 | 311.203 | 38.543 | 87.61% | 87.37% |
| single 512 | 351.046 | 87.921 | 74.95% | 75.33% |
| many 512 | 318.621 | 180.345 | 43.40% | 23.76% |
| nested 512 | 354.499 | 87.543 | 75.31% | 74.96% |
| compile 4 | 819.864 | 640.932 | 21.82% | 0.88% |
| compile 64 | 2615.083 | 1918.843 | 26.62% | 1.69% |
| compile 256 | 8672.972 | 6104.847 | 29.61% | 1.36% |

For full compilation PHP-FPM rotated four persistent workers, measuring 256 requests per worker and size after eight warmups. All workers used the same loader for the compiler pass. Autoload includes loading the class. Loaded calls `class_exists` before timing. Preload loads the class at worker startup. Each request checked the initial loading state, the source path, the service IDs and construction of the last consumer. The disabled worker loaded the new extension with both alias functions disabled. These gains apply when rebuilding the container. Requests using an existing cache skip this compiler pass.

| Pass loading | Consumers | PHP µs | Previous µs | Disabled µs | Extension µs | Saved vs previous | Saved vs disabled |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| autoload | 4 | 1121.3 | 968.5 | 968.2 | 952.9 | 1.61% | 1.58% |
| autoload | 64 | 3089.0 | 2383.9 | 2382.7 | 2326.1 | 2.42% | 2.37% |
| autoload | 256 | 9125.7 | 6680.2 | 6714.1 | 6548.5 | 1.97% | 2.47% |
| loaded | 4 | 1148.2 | 977.4 | 959.6 | 971.0 | 0.65% | -1.19% |
| loaded | 64 | 3079.0 | 2373.3 | 2369.7 | 2336.2 | 1.56% | 1.41% |
| loaded | 256 | 9039.6 | 6686.5 | 6663.8 | 6531.9 | 2.31% | 1.98% |
| preload | 4 | 1125.5 | 955.6 | 959.6 | 962.1 | -0.68% | -0.26% |
| preload | 64 | 3074.1 | 2353.3 | 2355.3 | 2298.2 | 2.34% | 2.42% |
| preload | 256 | 9087.1 | 6674.2 | 6675.7 | 6511.1 | 2.44% | 2.47% |

An initial four-consumer run included loading the pass in the timer for this build. The previous build had required the file during setup. That comparison overstated the new build's cost by including different work in each timer. The table uses matched loading conditions. Repeating the four-consumer autoload case across four fresh worker sets with a rotating startup order gave pooled medians of 963.9 µs previously and 958.2 µs now over 2,048 compilations per build. With the class loaded before timing, repeating the same protocol gave 948.0 µs previously, 946.0 µs with both new functions disabled and 942.2 µs with both enabled. With preload the corresponding medians were 953.8, 951.5 and 947.1 µs. Small full compilation differences vary across worker sets.

Timing just the pass on the same containers isolates the amount of work saved. Each worker ran 384 measured requests per size, each averaging 256 passes after a warmup.

| OPcache | Consumers | PHP µs | Previous µs | Disabled µs | Extension µs | Saved vs previous |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| normal | 4 | 4.139 | 4.164 | 4.795 | 0.578 | 86.12% |
| normal | 64 | 45.224 | 45.395 | 52.553 | 3.433 | 92.44% |
| normal | 256 | 177.095 | 177.274 | 205.174 | 12.746 | 92.81% |
| preload | 4 | 4.183 | 4.177 | 4.880 | 0.569 | 86.37% |
| preload | 64 | 45.198 | 45.407 | 52.715 | 3.422 | 92.46% |
| preload | 256 | 176.354 | 176.462 | 205.427 | 12.726 | 92.79% |

## Unused service removal

[RemoveUnusedDefinitionsPass](../src/Symfony/Component/DependencyInjection/Compiler/RemoveUnusedDefinitionsPass.php) asks [Rust](src/dependency_injection/unused_definitions.rs) to find the definitions a container still needs. Public aliases queue their direct targets. Public definitions are visited in registration order, even if an alias already queued one. A breadth-first traversal then follows references to private services. Missing IDs and references with `IGNORE_ON_UNINITIALIZED_REFERENCE` do not retain services. The queue holds each service at most once. Zend handles numeric IDs and the traversal skips deleted positions.

The extension returns `true` when every definition is reachable. Otherwise PHP receives a set of retained keys in registration order. PHP still removes unused definitions in the original loop and accounts for environment variables, serialization, error definitions and compiler logs.

The [bridge](src/zend_bridge.c) borrows ordinary objects during the scan. It visits arguments, properties, method calls and tracked callables in PHP order. Only method lists whose keys, cursor and next append index already match the setter's output can bypass normalization. String callables, service closures with an observable setter, expressions, custom objects, references to variables and deep inputs can require PHP. A single definition is limited to 48 nesting levels and 65,536 visited values per scan.

If a callback is needed, PHP controls traversal and can still ask Rust to collect the ordered IDs for an ordinary definition. These lists preserve duplicate and missing IDs so callbacks see the original queue. Pass subclasses retain their protected traversal. Neither scan stores PHP objects between calls.

### Retention validation

[Boundary tests](tests/UnusedDefinitionsTest.php) cover alias chains, weak references, numeric keys, nested arguments, changes during a callback, method list normalization and recovery after an exception. The [integration check](integration/di-unused-definitions.php) installs a namespace override before and after the first closure setter. An isolated build that inverted the weak reference rule produced 14 failures and 116 errors in the unchanged DI suite, with and without preload.

Across 12,288 generated graphs, the retained services, removed IDs, logs, change flags, environment counters and callback traces matched pinned PHP after two passes. The full scan handled 7,889 graphs directly, including all 4,096 ordinary graphs. The rest exercised the PHP traversal and pass subclasses. The comparisons ran with release and debug PHP, OPcache, tracing JIT, both preload modes, the PHP fallback and both helpers disabled. The previous extension also matched on release PHP.

Another 4,096 sequences checked object collection and pass reuse. In a 32,768-service cycle, removing the service at position 30,000 made 2,767 more definitions unreachable. Both PHP builds retained the first 30,000 services. A separate Rust consumer using the packaged library matched the service selection of both PHP builds on 4,096 graphs.

### Retention measurements

Run [the benchmark](benchmarks/di-unused-definitions.php) with [the runner](tools/benchmark-json-controller.py) and `--container-unused-definitions --rounds 31 --iterations 4096`. The first 18 rows time the pass on a prepared container. Chain and cycle cases exercise the queue. Fanout references every service from one public definition. Alias cases reach a private root through a public alias. Weak cases remove half the definitions and include their serialization and logging. The benchmark restores them before the next timed pass. Mixed cases use a service closure at the root. The final three rows time `compile()` on a fresh container with one provider. Service construction is checked outside the timer.

The first three numeric columns compare medians with pinned PHP on macOS arm64 and PHP 8.5.6 with OPcache. A second run of 21 rounds at 2,048 iterations also had lower medians in all 21 cases. The last column compares with [the previous extension](https://github.com/taciclei/symfony/commit/9b4b5bd673a6447cb5460498264d63d10c60f919) in a separate 21-round run with rotating execution order.

| Case | PHP µs | Extension µs | Time saved vs PHP | Time saved vs previous |
| --- | ---: | ---: | ---: | ---: |
| chain 4 | 4.404 | 0.407 | 90.75% | 90.50% |
| fanout 4 | 4.258 | 0.403 | 90.54% | 90.48% |
| cycle 4 | 4.545 | 0.435 | 90.43% | 90.37% |
| alias 4 | 4.550 | 0.476 | 89.55% | 89.39% |
| weak 4 | 7.178 | 2.011 | 71.98% | 56.91% |
| mixed 4 | 4.656 | 2.825 | 39.33% | 38.28% |
| chain 64 | 49.638 | 3.265 | 93.42% | 93.22% |
| fanout 64 | 46.053 | 3.141 | 93.18% | 93.04% |
| cycle 64 | 49.229 | 3.258 | 93.38% | 93.20% |
| alias 64 | 49.490 | 3.333 | 93.26% | 93.10% |
| weak 64 | 89.531 | 25.491 | 71.53% | 49.57% |
| mixed 64 | 49.672 | 20.711 | 58.31% | 58.02% |
| chain 512 | 389.385 | 26.387 | 93.22% | 93.10% |
| fanout 512 | 359.731 | 23.059 | 93.59% | 93.62% |
| cycle 512 | 390.158 | 26.194 | 93.29% | 93.27% |
| alias 512 | 387.599 | 26.764 | 93.09% | 93.10% |
| weak 512 | 704.543 | 200.904 | 71.48% | 47.47% |
| mixed 512 | 388.113 | 154.125 | 60.29% | 59.44% |
| compile 4 | 825.899 | 648.152 | 21.52% | 1.75% |
| compile 64 | 2666.062 | 1924.282 | 27.82% | 3.35% |
| compile 256 | 8730.819 | 6281.930 | 28.05% | 0.50% |

### Container compilation with service retention in PHP-FPM

A separate PHP-FPM worker ran each backend. After eight warmups, 256 requests per worker and size rotated and reversed the order of the four builds. The comparison checked the service list and constructed consumer type. The disabled column uses the same extension with both new helpers disabled.

| OPcache | Consumers | PHP µs | Previous µs | Disabled µs | Extension µs | Time saved vs previous | Time saved vs disabled |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| normal | 4 | 1129.1 | 962.1 | 961.6 | 964.8 | -0.29% | -0.33% |
| normal | 64 | 3086.4 | 2382.6 | 2415.0 | 2377.8 | 0.20% | 1.54% |
| normal | 256 | 9083.9 | 6844.8 | 6828.6 | 6719.6 | 1.83% | 1.60% |
| preload | 4 | 1106.8 | 946.0 | 943.0 | 939.4 | 0.70% | 0.39% |
| preload | 64 | 3035.4 | 2373.7 | 2385.7 | 2341.1 | 1.38% | 1.87% |
| preload | 256 | 9120.4 | 6849.2 | 6872.5 | 6700.8 | 2.17% | 2.50% |

The table uses a run after validation finished. An initial five-round CLI pilot during tests took 6.04% longer than the previous extension for four consumers. The separate 21-round run saved 1.75% on that case. PHP-FPM without preload took 2.75 µs longer than the previous extension for four consumers. When timed separately on the same four-consumer shape, the pass took 0.383 µs per call compared with 3.952 µs previously. With preload, it took 0.386 µs compared with 3.939 µs. This check used 384 requests per worker and 256 calls per request after warmup. Small changes in full compilation time vary with system load. Requests using a cached container skip the pass.

## Service reference analysis

[AnalyzeServiceReferencesPass](../src/Symfony/Component/DependencyInjection/Compiler/AnalyzeServiceReferencesPass.php) uses [Rust](src/dependency_injection/reference_analysis.rs) to collect one definition's references in declaration order. Each occurrence keeps its original PHP object. Alias chains resolve against the pass snapshot. The [native writer](#building-service-reference-graphs) connects the resulting edges to the existing graph when all touched nodes are eligible. For a method that returns a new instance, the properties and every call through the last such method belong to construction. The remaining setters and configurator are omitted in constructor-only mode.

Inline definitions inherit the current construction phase. Lazy arguments, weak references, iterators in factories and proxy availability determine the flags on each edge. The [bridge](src/zend_bridge.c) reads checked fields without invoking callbacks. It requires an ordinary builder with the same definitions array as the pass. A changed snapshot, a custom getter, a string factory, an expression, a sparse array or a reference to a PHP variable can send the whole definition back to the PHP traversal. The same applies beyond 48 levels or 65,536 visited values. The first autoload of graph nodes and edges stays in PHP so an autoloader can still change a later target.

### Service analysis validation

[Boundary tests](tests/ReferenceAnalysisTest.php) check object identity, duplicate references, withers, nested lazy arguments and a callback that replaces a service. The [integration check](integration/di-reference-analysis.php) covers class loading, repeated passes and whole-definition fallback. An isolated build that cleared the lazy flag produced ten failures and eight errors in the unchanged DI suite, with and without preload.

For 3,072 generated definitions, both constructor modes and both proxy settings produced 12,288 ordered graph comparisons. Incoming and outgoing edges, target IDs, reference identity and all five edge flags matched pinned PHP on release and debug builds with OPcache and tracing JIT, with and without preload. The same comparisons covered the PHP fallback, the disabled helper and the previous release extension. An additional 4,096 sequences per build exercised pass reuse after exceptions, deep inputs and reference lifetimes. Weak references to the graph objects cleared after collection. A separate consumer of the packaged Rust library matched 4,096 sequences of resolved dependencies against both PHP builds.

### Service analysis measurements

Run [the benchmark](benchmarks/di-reference-analysis.php) with [the runner](tools/benchmark-json-controller.py) and `--container-reference-analysis --rounds 31 --iterations 4096`. The first 18 rows time a full pass on a prepared builder with 4, 64 or 512 consumers. Empty cases contain scalar arguments. Alias cases follow two links. Wither cases have a property and two calls. The last three rows time `compile()` on a fresh builder with one provider. Service construction is verified outside the timer.

The first three numeric columns use medians on macOS arm64 with PHP 8.5.6 and OPcache. A second run of 21 rounds at 2,048 iterations confirmed lower medians than pinned PHP in all 21 cases. The last column compares against [the previous extension](https://github.com/taciclei/symfony/commit/dab7761cd4c8cc18f3565980720ede6e801ed215) in a separate 21-round run that rotated the order of three builds.

| Case | PHP µs | Extension µs | Time saved vs PHP | Time saved vs previous |
| --- | ---: | ---: | ---: | ---: |
| empty 4 | 5.844 | 2.057 | 64.79% | 64.53% |
| direct 4 | 9.665 | 5.345 | 44.70% | 44.08% |
| alias 4 | 11.884 | 6.862 | 42.26% | 41.21% |
| iterator 4 | 13.507 | 7.803 | 42.23% | 42.27% |
| wither 4 | 19.639 | 10.097 | 48.59% | 49.27% |
| nested 4 | 14.000 | 5.531 | 60.49% | 60.69% |
| empty 64 | 68.709 | 19.514 | 71.60% | 70.96% |
| direct 64 | 126.762 | 69.382 | 45.27% | 45.18% |
| alias 64 | 136.546 | 71.725 | 47.47% | 46.92% |
| iterator 64 | 191.555 | 108.806 | 43.20% | 43.24% |
| wither 64 | 285.834 | 145.696 | 49.03% | 48.67% |
| nested 64 | 198.161 | 72.181 | 63.57% | 63.71% |
| empty 512 | 540.562 | 150.378 | 72.18% | 72.02% |
| direct 512 | 998.040 | 539.277 | 45.97% | 45.73% |
| alias 512 | 1056.497 | 555.355 | 47.43% | 47.35% |
| iterator 512 | 1501.174 | 857.104 | 42.90% | 42.38% |
| wither 512 | 2284.099 | 1168.954 | 48.82% | 50.01% |
| nested 512 | 1576.611 | 570.712 | 63.80% | 63.93% |
| compile 4 | 819.728 | 647.281 | 21.04% | 1.60% |
| compile 64 | 2675.584 | 1966.958 | 26.48% | 10.34% |
| compile 256 | 8820.542 | 6414.167 | 27.28% | 11.43% |

### Full compilation in PHP-FPM

Each backend ran in a separate persistent worker. After eight warmups, the comparison rotated and reversed the order of the four backends over 256 requests per worker and size. The checks compared the list of services and the instantiated consumer class. The disabled column uses the same binary with only `symfony_rust_reference_analysis` disabled.

| OPcache | Consumers | PHP µs | Previous µs | Disabled µs | Extension µs | Time saved vs previous | Time saved vs disabled |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| normal | 4 | 1109.8 | 969.4 | 979.9 | 968.4 | 0.11% | 1.18% |
| normal | 64 | 3055.5 | 2594.9 | 2615.0 | 2406.2 | 7.27% | 7.98% |
| normal | 256 | 9052.2 | 7632.1 | 7722.0 | 6843.4 | 10.33% | 11.38% |
| preload | 4 | 1123.6 | 964.0 | 972.8 | 959.8 | 0.43% | 1.33% |
| preload | 64 | 3093.9 | 2613.7 | 2619.4 | 2419.5 | 7.43% | 7.63% |
| preload | 256 | 9231.6 | 7841.1 | 7870.0 | 6920.8 | 11.74% | 12.06% |

The table uses a run after the validation suites finished. In a first run alongside tests and compilation, four consumers without preload took 3.14% longer than the previous extension and 1.59% longer than the disabled helper. Small differences depend on system load. These measurements cover container compilation. A request that loads a cached container does not execute this compiler pass.

## Circular references during compilation

[CheckCircularReferencesPass](../src/Symfony/Component/DependencyInjection/Compiler/CheckCircularReferencesPass.php) hands the current graph to [Rust](src/dependency_injection/reference_cycles.rs). The traversal uses an explicit stack. Each node records its position on the active path, so a reference to an ancestor can identify the start of the cycle without searching the entire path. The compiler still visits roots and outgoing edges in their original order. PHP raises the original exception with the repeated suffix of the path.

The [bridge](src/zend_bridge.c) uses the live graph's keys and checks that each destination is still the registered object. It compacts sparse numeric indices without changing the keys or the caller's objects. The pass retains deferred IDs between runs, revisits concrete references and preserves PHP's path update on the first deferred edge. All native borrows end before PHP resumes. Custom nodes or edges, replaced destinations and user-defined conversions go through the original getters. Search and pop have separate function bindings because a self reference can throw before the first pop.

### Reference graph validation

The [boundary tests](tests/ReferenceCyclesTest.php) exercise the exact first cycle, numeric IDs, pass reuse, changed destinations and a throwing getter. The [integration check](integration/di-reference-cycles.php) installs namespace functions before and after the traversal. An isolated build that dropped cycle reports failed the new check and ten unchanged DI tests in both preload modes.

A deterministic comparison covered 12,288 graphs with repeated pass instances, weak and lazy edges, mixed values and binary or numeric IDs. Exception messages, paths and the three pass properties matched the pinned PHP implementation on release and debug PHP, with and without preload. The results also matched without the extension, with the helper disabled and with the previous extension on release PHP. Another 96 comparisons covered different installation orders for custom search and pop functions, with OPcache on and off. A Rust unit test follows 32,768 edges without recursive calls. An additional PHP check traversed a chain of the same length, then closed the loop at node 16,384. Both builds reproduced the full suffix, exception message and service completion order. Each build also passed 4,096 checks of independent writes to a shared deferred set.

A single PHP-FPM worker for each backend handled 324 requests per preload setting. The comparison alternated namespace functions and graph shapes. The current extension, the previous extension and pinned PHP produced the same results. Weak references to the last graph's nodes cleared after collection on every request.

### Reference graph measurements

Run [the benchmark](benchmarks/di-reference-cycles.php) through [the runner](tools/benchmark-json-controller.py) with `--container-reference-cycles --rounds 31 --iterations 4096`. The first 18 rows measure one invocation of the pass on a graph built before timing. The number is the length of the initial chain. Diamond graphs also link to the next node beyond each immediate target. Cycle rows add a final edge to the second node and include exception handling. The last three rows measure a full `compile()` on a fresh builder with one provider and the indicated number of public consumers. Service construction is verified outside the timer.

The first three numeric columns compare medians with pinned PHP on macOS arm64. All 21 cases also had lower medians in a second run with 21 rounds of 2,048 iterations. The last column uses a separate 21-round comparison against [481bd36b3d](https://github.com/taciclei/symfony/commit/481bd36b3dc61897adae4b2f3b2893ece52810c1) rotating the order of the three builds. The previous build gives the incremental change for the whole process, including timing variation between runs.

| Case | PHP µs | Extension µs | Time saved vs PHP | Time saved vs previous |
| --- | ---: | ---: | ---: | ---: |
| chain 4 | 1.901 | 0.531 | 72.08% | 71.87% |
| diamond 4 | 2.246 | 0.548 | 75.61% | 75.54% |
| lazy 4 | 0.978 | 0.424 | 56.69% | 56.93% |
| weak 4 | 1.041 | 0.425 | 59.19% | 59.12% |
| numeric 4 | 1.924 | 0.567 | 70.55% | 70.67% |
| cycle 4 | 1.972 | 1.023 | 48.14% | 47.57% |
| chain 64 | 36.223 | 3.294 | 90.91% | 90.45% |
| diamond 64 | 43.951 | 3.672 | 91.65% | 91.61% |
| lazy 64 | 12.785 | 1.968 | 84.61% | 84.20% |
| weak 64 | 13.775 | 1.955 | 85.81% | 85.52% |
| numeric 64 | 36.609 | 3.641 | 90.05% | 89.73% |
| cycle 64 | 28.518 | 4.008 | 85.95% | 85.69% |
| chain 512 | 796.962 | 31.178 | 96.09% | 96.02% |
| diamond 512 | 869.335 | 37.266 | 95.71% | 95.75% |
| lazy 512 | 104.099 | 16.874 | 83.79% | 83.56% |
| weak 512 | 113.473 | 17.230 | 84.82% | 84.56% |
| numeric 512 | 819.686 | 32.538 | 96.03% | 95.95% |
| cycle 512 | 733.404 | 33.212 | 95.47% | 95.45% |
| compile 4 | 816.884 | 657.833 | 19.47% | -0.70% |
| compile 64 | 2669.698 | 2195.677 | 17.76% | -0.85% |
| compile 256 | 8613.486 | 7130.639 | 17.22% | -0.49% |

A first check of a single lazy edge took 3.84% longer than PHP. The final version shares an unchanged deferred set using PHP copy-on-write, stores visitation state locally for up to four nodes and stacks a parent only when descending. A separate comparison across chain lengths one and two used 31 rounds of 4,096 iterations. For a single lazy edge the medians were 379.5 ns for PHP, 392.3 ns for the first prototype and 298.3 ns for the final version. Across all 12 small cases the extension saved 21.40% to 63.00% against PHP.

In the CLI comparison full compilation took 0.49% to 0.85% longer than in the previous build. To investigate, we timed one compile per PHP-FPM request and alternated four workers. Every set used eight warmups and 256 timed requests per worker. The disabled column uses the current extension with only the reference traversal helper disabled. Each request checked the service list, retrieved a consumer and verified whether the pass used the helper. The last two columns show time saved by the current extension. Negative values indicate a slowdown.

| Preload | Consumers | PHP µs | Previous µs | Disabled µs | Extension µs | vs previous | vs disabled |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| normal | 4 | 1057.5 | 915.9 | 917.1 | 917.6 | -0.19% | -0.06% |
| normal | 64 | 2921.3 | 2473.8 | 2489.3 | 2483.6 | -0.40% | 0.23% |
| normal | 256 | 8698.2 | 7347.3 | 7353.9 | 7332.6 | 0.20% | 0.29% |
| preload | 4 | 1046.7 | 897.8 | 894.0 | 893.0 | 0.53% | 0.11% |
| preload | 64 | 2917.4 | 2464.4 | 2455.6 | 2459.5 | 0.20% | -0.16% |
| preload | 256 | 8683.8 | 7344.2 | 7336.4 | 7297.8 | 0.63% | 0.53% |

Full compilation saved 13.23% to 15.96% against PHP and ranged from 0.40% slower to 0.63% faster against the previous build under FPM. The isolated traversal results do not establish a uniform incremental gain on full compilation.

Before the small graph optimization, the preceding eleven benchmarks ran with 13 rounds of 2,048 iterations alongside validation. The extension had a lower median in 316 of 318 cases. We then repeated all 44 cases of `--container-dumper-text` separately using 31 rounds of 4,096 iterations. All 44 medians were lower than PHP in the separate run. The table shows both original slowdowns and their repeat measurements. After the optimization we repeated all 318 cases alongside validation. The extension had a lower median in 318 cases.

| Benchmark | Case | Initial time saved | Separate run time saved |
| --- | --- | ---: | ---: |
| dumper-text | relative dump split 4 | -2.04% | 20.11% |
| dumper-text | relative dump split 64 | -5.78% | 25.63% |

### First generation after graph traversal

The [first dump workload](#first-dump-with-references) registers one provider and the listed consumers, compiles the graph and generates a container once per PHP-FPM request. Each range covers both sharing modes, output layouts and preload settings, using 192 requests per configuration after warmup. The table compares with pinned PHP except for the last column. Negative savings mean extra time. The resource comparison verifies each build's compiler pass path and accounts for that one file location when comparing the serialized resource lists.

We took these measurements before the small graph optimization. The first run overlapped with other validation. Without a target directory, the complete cycle at 16 consumers ranged from 34.55% slower to 16.62% faster. We repeated every size without a target directory separately. Those rows below use the separate measurements.

| Target directory | Consumers | Total time saved | Total CPU saved | First dump time saved | First dump vs previous |
| --- | ---: | ---: | ---: | ---: | ---: |
| Off | 4 | 9.93% to 12.12% | 10.12% to 12.09% | -2.33% to 1.80% | -3.66% to 0.74% |
| Off | 8 | 11.14% to 14.56% | 11.23% to 13.69% | 7.17% to 10.24% | -0.82% to 1.63% |
| Off | 16 | 14.26% to 16.17% | 13.96% to 15.93% | 18.92% to 22.33% | -0.50% to 1.49% |
| Off | 64 | 18.82% to 20.04% | 18.90% to 20.07% | 34.02% to 37.34% | -1.03% to 1.13% |
| On | 4 | 6.58% to 14.31% | 6.79% to 12.67% | -10.76% to -1.93% | -2.34% to 3.30% |
| On | 8 | 10.83% to 12.24% | 10.76% to 12.22% | 1.58% to 7.13% | -0.82% to 2.02% |
| On | 16 | 11.80% to 15.38% | 11.72% to 15.05% | 12.96% to 21.04% | 0.16% to 2.17% |
| On | 64 | 18.69% to 20.15% | 18.83% to 20.11% | 32.30% to 37.06% | 0.19% to 2.63% |

An isolated run of the final build with 384 requests per configuration at four consumers without a target directory saved 6.68% to 10.99% over the complete cycle against PHP. The first dump alone ranged from 9.11% slower to 0.74% faster against PHP and ranged from 1.35% slower to 1.88% faster against the previous extension. Small first dumps remain an open performance issue.

## Eager service classes

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) asks [Rust](src/dependency_injection/service_classes.rs) to validate and quote literal class names for ordinary, non-lazy definitions. PHP owns the export cache. The first call exercises PHP's original functions before the dumper reuses them. Class validation, new exports and environment lookup are tracked separately, so a short name cannot bypass the first environment check on a longer one. The bridge retains the parameter bag field offset for the request and reads the current bag on each call.

PHP handles custom builders and definitions, lazy services, interpolation, paths, potential environment placeholders, invalid names and exported literals above 4,096 bytes. It also handles namespace overrides, nonstandard regular expression settings and uninitialized directory rules. The [tests](tests/ServiceClassesTest.php) change the class, getters and builder between exports. The [integration check](integration/di-service-classes.php) installs a custom exporter at different times and replaces the builder's parameter bag.

A local comparison exercised 29,584 cases in each combination of release or debug PHP, preloading on or off and a target directory present or absent. Generated code, exports, exceptions and regular expression status matched the pinned implementation. The same comparisons passed without the extension and with the new helper disabled. Release PHP also accepted the previous extension. An additional check installed a custom `stripos` at seven points and compared the calls with PHP. A deliberately incorrect class literal in a separate build caused 38 errors and 49 failures in the unchanged DI suite and failed the new integration check.

### Class generation and repeated dumps

Run the [benchmark](benchmarks/di-service-classes.php) through [the runner](tools/benchmark-json-controller.py) with `--container-service-classes --rounds 31 --iterations 4096`. Class rows time one service statement. The two new-name cases use distinct classes throughout. Dump rows time one complete generation from a compiled builder, with at least three dumps per round. Relative cases configure a target file. A second comparison used 21 rounds of 2,048 iterations. All 20 cases had lower median times with the extension in both runs.

The last column comes from a separate comparison with [313b8464ec](https://github.com/taciclei/symfony/commit/313b8464ec03a4de47a07f87d9debdf639a04548) using 31 rounds of 4,096 iterations and alternating the order of the two builds. A separate output comparison checked the generated statements, export tables and container files. It verified each checkout's Composer path before comparing the preload scripts.

| Case | Unit | PHP | Extension | Time saved vs PHP | Time saved vs previous |
| --- | --- | ---: | ---: | ---: | ---: |
| class short | ns | 1680.46 | 531.38 | 68.38% | 39.01% |
| class qualified | ns | 1776.37 | 546.72 | 69.22% | 38.02% |
| class root | ns | 1727.25 | 541.22 | 68.67% | 38.48% |
| class binary | ns | 1726.79 | 542.91 | 68.56% | 38.04% |
| class long | ns | 1936.24 | 650.53 | 66.40% | 32.86% |
| class mixed | ns | 1753.05 | 561.17 | 67.99% | 37.49% |
| class new | ns | 1986.72 | 671.69 | 66.19% | 40.81% |
| class new qualified | ns | 2210.04 | 813.80 | 63.18% | 35.74% |
| class dump single 4 | µs | 47.71 | 30.72 | 35.62% | 7.86% |
| class dump split 4 | µs | 65.68 | 48.17 | 26.66% | 4.72% |
| relative dump single 4 | µs | 49.68 | 35.00 | 29.54% | 4.78% |
| relative dump split 4 | µs | 69.12 | 53.08 | 23.20% | 3.32% |
| class dump single 64 | µs | 580.12 | 350.73 | 39.54% | 7.13% |
| class dump split 64 | µs | 670.88 | 422.98 | 36.95% | 6.31% |
| relative dump single 64 | µs | 592.85 | 361.14 | 39.08% | 6.73% |
| relative dump split 64 | µs | 687.63 | 433.38 | 36.98% | 6.27% |
| class dump single 256 | µs | 2299.49 | 1371.52 | 40.36% | 7.67% |
| class dump split 256 | µs | 2605.86 | 1630.84 | 37.42% | 6.48% |
| relative dump single 256 | µs | 2368.43 | 1429.93 | 39.63% | 7.88% |
| relative dump split 256 | µs | 2649.78 | 1655.76 | 37.51% | 6.66% |

The earlier ten benchmarks also ran with 13 rounds of 2,048 iterations alongside other checks. All 298 cases had lower medians than pinned PHP. The ranges below cover each benchmark's individual cases.

| Option | Cases | Time saved |
| --- | ---: | ---: |
| `--container-instance-sharing` | 18 | 12.00% to 77.13% |
| `--container-simple-roots` | 36 | 20.78% to 73.53% |
| `--container-dynamic-factories` | 36 | 23.28% to 92.82% |
| `--container-reference-roots` | 36 | 24.05% to 77.08% |
| `--container-relative-paths` | 36 | 17.73% to 93.14% |
| `--container-dumper-text` | 44 | 1.65% to 54.37% |
| `--container-instance-statements` | 24 | 19.53% to 92.99% |
| `--container-instance-expressions` | 22 | 17.17% to 85.73% |
| `--container-object-factories` | 24 | 15.49% to 86.62% |
| `--container-service-calls` | 22 | 15.34% to 69.87% |

### First generation with eager classes

The [first dump workload](#first-dump-with-references) registers one provider and the listed consumers, compiles the builder and generates the container once per PHP-FPM request. Each range covers shared and unshared consumers, both output layouts and both preload modes, with 192 requests per configuration after warmup. The last column measures only generation against the previous extension. Other savings compare with PHP. A negative value means extra time.

The initial run overlapped with other validation. For example, registration through generation at four consumers without a target directory ranged from 10.15% slower to 28.15% faster. The table uses a separate repeat for every size without a target directory. Rows with a target directory show the initial run.

| Target directory | Consumers | Total time saved | Total CPU saved | First dump time saved | First dump vs previous |
| --- | ---: | ---: | ---: | ---: | ---: |
| Off | 4 | 8.97% to 10.86% | 8.96% to 10.90% | -5.23% to -1.29% | -1.56% to 1.16% |
| Off | 8 | 10.15% to 12.41% | 10.17% to 12.39% | 2.82% to 7.38% | 0.12% to 3.32% |
| Off | 16 | 12.97% to 14.31% | 13.09% to 14.16% | 14.93% to 18.79% | 0.69% to 3.57% |
| Off | 64 | 18.55% to 19.67% | 18.47% to 19.63% | 32.41% to 36.16% | 2.89% to 5.13% |
| On | 4 | 8.29% to 10.70% | 8.22% to 10.48% | -8.54% to -1.89% | -1.41% to 2.01% |
| On | 8 | 10.77% to 12.63% | 10.65% to 12.62% | 2.66% to 6.19% | -0.79% to 2.39% |
| On | 16 | 13.55% to 14.69% | 13.46% to 14.65% | 15.36% to 19.28% | 0.63% to 3.22% |
| On | 64 | 18.88% to 19.78% | 18.88% to 19.77% | 32.85% to 36.31% | 2.87% to 4.97% |

A further isolated run of 384 requests per configuration at four consumers without a target directory saved 9.50% to 10.97% over the whole cycle. The first dump alone took 0.12% to 5.82% longer against PHP and ranged from 0.98% slower to 1.43% faster against the previous extension. Repeated dumps do not establish a gain on small first dumps.

## Reusing the first constructor and factory checks

When a class has no cached export, [PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) first generates the expression in PHP. The [Rust writer](src/dependency_injection/instance_statements.rs) now records which calls PHP exercised while formatting that expression. The next statement can reuse the checks. A static factory with no arguments leaves its first join to PHP. Prefixes, joins and individual argument values each require their own checks. A namespace override or invalid target keeps the corresponding work in PHP.

[Service lookup](src/dependency_injection.rs) now hands the argument writer a borrowed definition, generated bytes or a null expression. The writer reuses the reference mode and resolved service ID without another alias walk or a temporary PHP string. The borrow ends before PHP regains control. No resolved service survives the call. The [boundary tests](tests/InstanceBindingsTest.php) change aliases between calls, and the [integration check](integration/di-instance-bindings.php) installs a custom join before or after the original calls.

A separate comparison installed ten namespace overrides at ten different stages. PHP and the extension produced the same callback traces with OPcache enabled and disabled on both builds.

A local comparison exercised 47,880 combinations per configuration, including typed references, all five invalid reference modes and the additional value 5, missing services, chained aliases, mutable targets and invalid parentheses. Results and exceptions matched the pinned PHP implementation with both PHP builds, both preload modes and both directory settings. Disabling the new helper kept the same output. Loading the previous extension also matched on release PHP. An isolated extension that appended a spurious comment after binding failed the new integration check and 50 tests in the unchanged DI suite.

### First three calls in a request

Each PHP-FPM request compiled an empty builder and initialized its dumper before timing three calls to `addNewInstance()`. The constructor has no arguments. The static factory takes one integer. Both use the prefix `return (`. Each row gives median microseconds over 384 requests after warmup. The previous column uses [32e1a90972](https://github.com/taciclei/symfony/commit/32e1a909729d02bb5d6643906262961fcbf0f863). Totals use the elapsed time for all three calls.

| Target | Preload | Call | PHP µs | Previous µs | Extension µs |
| --- | --- | --- | ---: | ---: | ---: |
| constructor | Off | First | 8.88 | 12.25 | 13.79 |
| constructor | Off | Second | 1.83 | 3.08 | 1.38 |
| constructor | Off | Third | 0.96 | 0.67 | 0.38 |
| constructor | Off | Total | 11.56 | 16.15 | 15.58 |
| factory | Off | First | 11.10 | 16.52 | 17.54 |
| factory | Off | Second | 2.38 | 4.77 | 1.67 |
| factory | Off | Third | 1.42 | 0.92 | 0.42 |
| factory | Off | Total | 14.92 | 22.31 | 19.90 |
| constructor | On | First | 8.75 | 12.73 | 14.00 |
| constructor | On | Second | 1.79 | 3.17 | 1.42 |
| constructor | On | Third | 0.96 | 0.67 | 0.33 |
| constructor | On | Total | 11.50 | 16.58 | 15.88 |
| factory | On | First | 11.48 | 17.10 | 18.10 |
| factory | On | Second | 2.38 | 4.92 | 1.62 |
| factory | On | Third | 1.46 | 0.83 | 0.42 |
| factory | On | Total | 15.40 | 23.00 | 20.31 |

Against pinned PHP, the first call took 55.39% to 59.99% longer and the three calls together took 31.94% to 38.04% longer. Against the previous extension, the second call saved 55.29% to 66.94% and the three calls together saved 3.48% to 11.68%.

### Repeated generation and full container dumps

Run the [benchmark tool](tools/benchmark-json-controller.py) with each option below and `--rounds 13 --iterations 2048`. The ranges compare per-case medians with pinned PHP on macOS arm64. The repeated benchmarks and first calls exercise different costs.

| Option | Cases | Time saved |
| --- | ---: | ---: |
| `--container-simple-roots` | 36 | -4.77% to 67.45% |
| `--container-dynamic-factories` | 36 | 1.26% to 94.13% |
| `--container-reference-roots` | 36 | 23.93% to 72.08% |
| `--container-relative-paths` | 36 | 20.17% to 93.24% |
| `--container-dumper-text` | 44 | -11.91% to 52.58% |
| `--container-instance-statements` | 24 | 13.64% to 93.40% |
| `--container-instance-expressions` | 22 | 13.67% to 85.44% |
| `--container-object-factories` | 24 | 10.58% to 86.50% |
| `--container-service-calls` | 22 | 12.67% to 70.30% |

These measurements ran alongside other validation. Of 280 cases, 274 had a lower median with the extension. We repeated both affected benchmarks separately using 31 rounds of 4,096 iterations. The following rows show every case with a slower median in either run. All 80 repeated cases ran faster than PHP in the separate run.

| Benchmark | Case | Initial time saved | Separate run time saved |
| --- | --- | ---: | ---: |
| dumper-text | text dump single 4 | -6.50% | 19.27% |
| dumper-text | text dump split 4 | -9.76% | 17.03% |
| dumper-text | relative dump split 4 | -11.91% | 17.88% |
| dumper-text | text dump split 64 | -7.20% | 22.16% |
| simple-roots | construction dump split 4 | -4.53% | 22.95% |
| simple-roots | relative dump split 4 | -4.77% | 20.15% |

For the [first dump workload](#first-dump-with-references), each PHP-FPM request registers one provider and the listed consumers, compiles the builder and dumps the container once. Each range covers shared and unshared services, both output layouts and both preload modes. Each configuration used 192 requests after warmup. The final column compares the first dump with the previous extension. All other columns compare with pinned PHP. Negative savings indicate extra time.

| Target directory | Consumers | Total time saved | Total CPU saved | First dump time saved | First dump vs previous |
| --- | ---: | ---: | ---: | ---: | ---: |
| Off | 4 | 5.66% to 15.40% | 1.43% to 11.78% | -11.26% to -1.43% | -1.18% to 2.69% |
| Off | 8 | 9.20% to 12.86% | 8.88% to 12.36% | -1.18% to 5.19% | -0.71% to 2.17% |
| Off | 16 | 8.00% to 16.81% | 9.55% to 14.67% | 11.04% to 15.02% | -2.76% to 2.31% |
| Off | 64 | 15.22% to 20.57% | 17.40% to 19.39% | 27.58% to 32.63% | -1.99% to 1.27% |
| On | 4 | 4.33% to 10.47% | 8.06% to 11.02% | -11.07% to -3.63% | 0.15% to 3.11% |
| On | 8 | 0.94% to 11.99% | 6.47% to 11.65% | -4.00% to 3.76% | -4.80% to 7.32% |
| On | 16 | 12.22% to 21.80% | 11.60% to 16.97% | 9.82% to 15.58% | -0.32% to 1.44% |
| On | 64 | 13.80% to 19.90% | 10.80% to 20.39% | 28.94% to 38.34% | -5.78% to 0.19% |

A separate run at four consumers without a target directory used 384 requests per configuration. The complete cycle took 7.09% to 10.16% less time than PHP. The first dump alone took 2.61% to 8.31% longer than PHP. Compared with the previous extension, that first dump ranged from 0.70% slower to 1.47% faster. Small first dumps remain a performance target.

## Parameter interpolation in generated PHP

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) uses a [Rust scanner](src/dependency_injection/dumper_text.rs) in two places. Before export, a whole parameter such as `%enabled%` keeps its type. A boolean can therefore become `true` in the generated code. After export, the scanner splits a string like `'Hello %name%'` into literal fragments and names. The two patterns differ. An embedded name cannot include a quote or begin immediately after another percent sign. In `%a%%b%` only the first name is interpolated.

PHP performs each lookup in order. It also retains environment expansion and directory handling. If no name occurs in the exported code, the extension returns the original string or uses the [percent writer](src/dependency_injection/quoting.rs) to collapse pairs. Otherwise PHP collapses pairs after inserting the resolved values. The first complete interpolation binds the original namespace functions before an export or a getter can register a replacement. The original PHP path handles custom bindings, reflected closures, non-default pattern settings, strings over 65,536 bytes and exports with more than 128 embedded names. A lookup that throws during replacement preserves the exception and PHP's pattern error.

The [boundary suite](tests/DumperTextTest.php) covers types, binary data, escaped and adjacent signs, lookup order, exceptions and both size limits. A [generated container](integration/di-dumper-text.php) runs the emitted code. A separate [namespace check](integration/di-dumper-text-hooks.php) registers replacements before, during and after the first export. In an additional comparison, all 49,175 inputs agreed with the pinned source in each of eight configurations covering release and debug PHP, preloading on and off, and the presence or absence of a target directory. The comparison includes produced bytes, exceptions and pattern errors. An isolated build that replaced plain exports with an incorrect literal caused 15 errors and 37 failures in the unchanged DI suite. The integration check also rejected it.

For a definition modified after compilation, `%count%%label%` with an integer count of 7 yields the invalid PHP expression `''.7.'%label%'` in both implementations. The byte comparisons preserve this upstream behavior. The executable check covers typed whole values and embedded strings.

### Measuring parameter interpolation

Run the [benchmark tool](tools/benchmark-json-controller.py) with `--container-dumper-text`. The [benchmark](benchmarks/di-dumper-text.php) verifies that the relative path includes `__DIR__` after setting the directory pattern for the isolated measurements. A full dump resets that pattern on return. The table gives median nanoseconds over 31 rounds at 4,096 iterations on macOS arm64 with PHP 8.5.6 and OPcache. Each full dump uses a new dumper and a compiled builder. The output matched across both Composer installations with preloading on and off.

A five-round pilot with 1,024 iterations measured slower relative dumps at four services. In the final benchmark, all four small dump cases saved 15.71% to 21.76% over 21 rounds and saved 17.81% to 21.50% over 31. In a separate 15-round comparison alternating three implementations with and without preloading, string exports saved 3.04% to 48.97% and full dumps saved 2.24% to 10.74% against the previous extension. All 144 cases from the simple root, dynamic factory, reference root and relative path benchmarks also improved over pinned PHP.

| Case | PHP ns | Extension ns | Time saved |
| --- | ---: | ---: | ---: |
| text short | 288.13 | 212.07 | 26.40% |
| text empty | 289.52 | 212.82 | 26.49% |
| text method | 289.72 | 213.38 | 26.35% |
| text class | 291.00 | 209.56 | 27.98% |
| text multiline | 287.93 | 216.19 | 24.92% |
| text path | 292.84 | 220.93 | 24.56% |
| text binary | 289.07 | 213.60 | 26.11% |
| text whole | 539.04 | 523.20 | 2.94% |
| text suffix | 825.05 | 781.34 | 5.30% |
| text embedded | 867.77 | 825.84 | 4.83% |
| text escaped | 325.33 | 237.80 | 26.90% |
| text mixed | 906.74 | 838.14 | 7.56% |
| text percent | 289.90 | 219.81 | 24.18% |
| text prefix | 820.21 | 770.69 | 6.04% |
| text long | 465.07 | 236.61 | 49.12% |
| text numeric | 292.65 | 216.19 | 26.13% |
| relative short | 342.71 | 203.46 | 40.63% |
| relative empty | 346.26 | 200.12 | 42.20% |
| relative method | 346.48 | 208.28 | 39.89% |
| relative class | 362.39 | 207.30 | 42.80% |
| relative multiline | 346.10 | 209.67 | 39.42% |
| relative path | 611.96 | 278.76 | 54.45% |
| relative binary | 343.77 | 206.89 | 39.82% |
| relative whole | 599.08 | 513.31 | 14.32% |
| relative suffix | 963.85 | 769.72 | 20.14% |
| relative embedded | 926.85 | 814.91 | 12.08% |
| relative escaped | 379.39 | 235.19 | 38.01% |
| relative mixed | 1060.11 | 832.35 | 21.48% |
| relative percent | 343.75 | 208.35 | 39.39% |
| relative prefix | 966.46 | 767.26 | 20.61% |
| relative long | 579.27 | 338.24 | 41.61% |
| relative numeric | 349.56 | 207.18 | 40.73% |
| text dump single 4 | 72496.75 | 56910.32 | 21.50% |
| text dump split 4 | 96125.49 | 75782.06 | 21.16% |
| relative dump single 4 | 78331.38 | 64378.74 | 17.81% |
| relative dump split 4 | 104143.88 | 83923.50 | 19.42% |
| text dump single 64 | 846291.69 | 620849.00 | 26.64% |
| text dump split 64 | 948833.31 | 706666.69 | 25.52% |
| relative dump single 64 | 901731.75 | 677281.25 | 24.89% |
| relative dump split 64 | 1001130.19 | 754367.19 | 24.65% |
| text dump single 256 | 3314833.25 | 2467968.75 | 25.55% |
| text dump split 256 | 3689000.00 | 2749145.75 | 25.48% |
| relative dump single 256 | 3627885.25 | 2602760.50 | 28.26% |
| relative dump split 256 | 3862073.00 | 2913604.00 | 24.56% |

### First dump after parameter interpolation

The PHP-FPM comparison reuses the [reference workload](#first-dump-with-references). One provider serves 4, 8, 16 or 64 consumers. Each request registers the services, compiles the builder and dumps a new container once. Each configuration used 192 requests after warmup. The ranges include single and split output, shared and unshared consumers and both preload modes. Positive values indicate savings against pinned PHP except in the final column, which compares the first dump with the previous extension.

| Target directory | Consumers | Total time saved | Total CPU saved | First dump time saved | First dump vs previous |
| --- | ---: | ---: | ---: | ---: | ---: |
| Off | 4 | 8.98% to 12.47% | 7.92% to 11.74% | -4.96% to -0.24% | 0.70% to 3.09% |
| Off | 8 | 9.28% to 11.57% | 7.57% to 11.66% | 1.86% to 5.35% | -1.50% to 2.65% |
| Off | 16 | 10.84% to 15.14% | 12.35% to 14.20% | 13.43% to 16.89% | -0.74% to 3.03% |
| Off | 64 | 17.55% to 19.09% | 17.91% to 18.80% | 30.37% to 33.16% | 1.22% to 2.88% |
| On | 4 | 8.76% to 10.76% | 8.73% to 10.68% | -6.99% to -2.95% | -0.59% to 1.90% |
| On | 8 | 10.65% to 12.69% | 10.70% to 12.43% | 2.61% to 5.60% | -0.66% to 1.92% |
| On | 16 | 12.68% to 14.67% | 12.63% to 14.48% | 14.14% to 17.16% | 0.30% to 1.86% |
| On | 64 | 18.29% to 19.23% | 18.11% to 18.94% | 30.69% to 33.74% | 1.67% to 3.66% |

A separate run of 384 requests per configuration at four consumers without a target directory saved 9.37% to 10.69% overall. The first dump alone took 0.23% to 3.64% longer against PHP and ranged from 0.23% slower to 1.83% faster against the previous extension. The small first dump still needs work.

## References in root services

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) can now skip a second pass over constructor and factory arguments when every reference needs no new variable. The [root planner](src/dependency_injection/simple_roots.rs) asks the [inline variable planner](src/dependency_injection/inline_variables.rs) for each exact `Reference` or `TypedReference`. The extension reads current aliases, service definitions, use counts, reserved names and circular references on every call. No service object or decision survives the call. Nested arrays share a budget of 4,096 values and a depth limit of 32.

A shared dependency that needs a temporary variable, a custom object or a reference in a setter, property or configurator keeps the ordinary traversal. The argument walk also accepts an eager `Closure::fromCallable` whose declared class is `Closure`. Lazy closures retain PHP's argument handling. PHP still resolves namespaced functions. The extension checks the global `array_filter` and `sprintf` implementations once per request before it can skip those calls. A user-defined replacement formatter receives the same calls during property writes, method calls, configuration and object factory generation.

[Root tests](tests/ReferenceRootsTest.php) cover emitted code and service creation. The [integration check](integration/di-reference-roots.php) exercises the native decision and changes to a live graph. A [replacement formatter](integration/di-service-format.php) checks twelve calls across four generated methods. An additional comparison ran 12,288 cases per configuration on release and debug PHP, with and without preloading. Each configuration produced 2,176 direct returns, 2,176 services with setup and 7,936 full traversals. Generated code, exceptions and callbacks matched PHP. Inverting native decisions in a separate build caused 15 upstream tests to fail, including `PhpDumperTest::testAddService`.

### Measuring references in root services

Run the [benchmark tool](tools/benchmark-json-controller.py) with `--container-reference-roots`. The [cases](benchmarks/di-reference-roots.php) cover twelve shapes for both the root body and the service method. The other twelve measurements dump a compiled builder with one shared provider and 4, 64 or 256 consumers, in one file or several, with or without a target directory. The table reports median nanoseconds across 31 rounds at 4,096 iterations. All 36 cases also improved in a separate 21-round run at 2,048 iterations. A further 72 cases from the simple root and dynamic factory benchmarks each improved over PHP.

In a separate 15-round comparison with and without preloading, the root body saved 18.21% to 22.76% and the complete method saved 8.53% to 24.76% against the previous extension. The generated bytes matched the original PHP implementation in every comparison.

| Case | PHP ns | Extension ns | Time saved |
| --- | ---: | ---: | ---: |
| root reference | 4856.73 | 3305.50 | 31.94% |
| root container | 3328.00 | 1762.65 | 47.04% |
| root multiple | 6806.36 | 2240.68 | 67.08% |
| root typed | 4806.27 | 1951.17 | 59.40% |
| root nested | 5842.98 | 2081.30 | 64.38% |
| root named | 4812.17 | 1965.78 | 59.15% |
| root method | 4371.66 | 2035.24 | 53.44% |
| root argument | 6340.50 | 2231.61 | 64.80% |
| root function | 4745.12 | 1925.09 | 59.43% |
| root static | 5054.12 | 1977.62 | 60.87% |
| root callable | 6965.74 | 2122.36 | 69.53% |
| root invokable | 6208.90 | 2060.95 | 66.81% |
| service reference | 7721.44 | 3923.83 | 49.18% |
| service container | 6075.44 | 3592.86 | 40.86% |
| service multiple | 9814.70 | 4202.31 | 57.18% |
| service typed | 7727.54 | 3844.16 | 50.25% |
| service nested | 8771.56 | 3994.14 | 54.46% |
| service named | 7686.20 | 3850.26 | 49.91% |
| service method | 7385.90 | 3951.01 | 46.51% |
| service argument | 9478.11 | 4203.45 | 55.65% |
| service function | 7649.74 | 3805.50 | 50.25% |
| service static | 8041.18 | 3909.02 | 51.39% |
| service callable | 10031.01 | 4068.28 | 59.44% |
| service invokable | 9235.27 | 4007.49 | 56.61% |
| construction dump single 4 | 85581.05 | 60589.36 | 29.20% |
| construction dump split 4 | 162351.73 | 86839.52 | 46.51% |
| relative dump single 4 | 94430.18 | 63929.20 | 32.30% |
| relative dump split 4 | 132293.95 | 93570.48 | 29.27% |
| construction dump single 64 | 981703.12 | 600645.81 | 38.82% |
| construction dump split 64 | 1080333.38 | 686583.31 | 36.45% |
| relative dump single 64 | 1004916.62 | 597768.25 | 40.52% |
| relative dump split 64 | 1300541.69 | 682567.69 | 47.52% |
| construction dump single 256 | 3874448.00 | 2301396.00 | 40.60% |
| construction dump split 256 | 4208406.25 | 2623146.00 | 37.67% |
| relative dump single 256 | 3973979.25 | 2332552.00 | 41.30% |
| relative dump split 256 | 4251281.25 | 2604323.00 | 38.74% |

### First dump with references

Each persistent PHP-FPM worker registered services, compiled a fresh builder and dumped it once per request. The ranges cover shared and unshared services, single and split containers and both preload modes. Service counts exclude the provider. Each configuration used 192 requests after warmup. Positive numbers indicate savings against pinned PHP, except in the final column which compares with the previous extension.

| Target directory | Services | Total time saved | Total CPU saved | First dump time saved | First dump vs previous |
| --- | ---: | ---: | ---: | ---: | ---: |
| Off | 4 | -0.44% to 20.13% | 5.27% to 10.48% | -9.93% to -4.61% | 3.23% to 6.37% |
| Off | 8 | 6.14% to 19.00% | 6.64% to 13.54% | -0.78% to 4.91% | 3.07% to 6.77% |
| Off | 16 | 8.29% to 21.17% | 10.17% to 12.78% | 11.30% to 14.74% | 4.83% to 8.15% |
| Off | 64 | 16.81% to 19.34% | 15.75% to 19.36% | 28.63% to 31.42% | 7.24% to 9.43% |
| On | 4 | 8.31% to 10.89% | 8.49% to 10.89% | -8.20% to -3.92% | 2.65% to 6.72% |
| On | 8 | 9.75% to 10.62% | 9.90% to 10.74% | -0.17% to 4.67% | 3.07% to 5.43% |
| On | 16 | 11.25% to 13.94% | 11.31% to 13.95% | 11.20% to 15.47% | 5.45% to 7.27% |
| On | 64 | 17.31% to 18.78% | 17.55% to 18.73% | 28.38% to 31.65% | 7.25% to 9.29% |

A separate 384-request run at four services without a target directory saved 7.71% to 10.20% overall. The first dump alone took 3.31% to 8.80% longer against PHP and saved 3.49% to 5.50% against the previous extension. With a target directory a 128-request repeat saved 4.30% to 10.23% overall at four services and saved 6.70% to 11.30% at eight. The first dump of a small container remains slower than PHP in some configurations.

## Dynamic factories

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) uses its existing entry point to render [dynamic factories](src/dependency_injection/dynamic_factories.rs) in a single buffer. A local variable keeps PHP's two-element callable syntax. A service or a definition already assigned to a variable uses a method call. Rust reads the current target and argument list on each call. Even an empty list needs the container tables to resolve the receiver.

A first-class callable keeps the method of a pair or selects `__invoke` for an invokable service. The method export and the original argument must be safe to reuse. Missing services, custom objects, lazy closure generation and invalid methods go through the PHP dumper. PHP binds the original namespace functions before Rust reuses them. The two argument joins bind independently on the first call with arguments. The partial object factory also checks that the global `sprintf` is still built in.

### Checking dynamic factories

The [boundary tests](tests/DynamicFactoriesTest.php) exercise changing arguments, reference values, mapped definitions, custom string conversion and exceptions. All six tests also passed with the native statement helper disabled. The [integration check](integration/di-dynamic-factories.php) executes a container with a shared catalogue and reads updated stock through ordinary factories and closures. Replacing the receiver call with a null expression in a separate build failed this check and twelve unchanged DI tests with and without preload.

A local comparison exercised 12,288 inputs per configuration on release and debug PHP with ordinary OPcache and with preload and tracing JIT configured. Every statement or exception class and message matched [pinned PHP](baseline.json). The helper emitted 2,744 local and 2,828 service results directly. The comparison included 3,552 exceptions. Traces matched for early and late namespace replacements of `preg_match`, `str_starts_with` and `implode` and for a replacement global `sprintf`. Another 27 cases checked local, service and static calls one byte below, at and above the 1 MiB statement limit.

### Measuring dynamic factories

Run the [benchmark](tools/benchmark-json-controller.py) with `--container-dynamic-factories --rounds 31 --iterations 4096` and `--extension` pointing to the release build. The [fixture](benchmarks/di-dynamic-factories.php) measures twelve expressions per receiver and twelve dumps of a compiled builder. Each dump has one shared provider in addition to the listed public services. Half of those services call `getIterator`, the rest use a first-class callable for `count` or `offsetGet`. The table shows median nanoseconds on macOS arm64 with PHP 8.5.6 and OPcache. A second run used 21 rounds of 2,048 iterations. Both local Composer installations produced identical bytes across backends, with and without preload.

A separate CPU comparison over 15 rounds of 4,096 calls with and without preload measured the change from the previous extension. Calls on variables saved 58.01% to 74.24% and calls on services saved 49.45% to 70.85%. The measurements cover container generation. They do not estimate request throughput on a deployed application. A 13-round repeat of 96 earlier cases for instance statements, function calls and special factories saved time against pinned PHP in every case.

| Case | PHP ns | Extension ns | Time saved |
| --- | ---: | ---: | ---: |
| variable empty | 443.52 | 209.29 | 52.81% |
| variable integer | 725.69 | 213.56 | 70.57% |
| variable named | 742.91 | 217.72 | 70.69% |
| variable nested | 2449.66 | 373.39 | 84.76% |
| variable variable | 565.55 | 220.87 | 60.95% |
| variable minimum | 689.23 | 192.73 | 72.04% |
| variable binary | 767.26 | 205.78 | 73.18% |
| variable boolean | 723.55 | 213.81 | 70.45% |
| variable several | 1373.45 | 248.26 | 81.92% |
| variable many | 8117.23 | 598.16 | 92.63% |
| variable prefix | 755.03 | 282.38 | 62.60% |
| variable pair | 1355.20 | 265.77 | 80.39% |
| service empty | 492.89 | 199.12 | 59.60% |
| service integer | 780.14 | 205.41 | 73.67% |
| service named | 808.40 | 209.94 | 74.03% |
| service nested | 2513.75 | 371.13 | 85.24% |
| service variable | 618.50 | 215.35 | 65.18% |
| service minimum | 742.68 | 184.28 | 75.19% |
| service binary | 825.00 | 192.73 | 76.64% |
| service boolean | 782.82 | 202.84 | 74.09% |
| service several | 1439.21 | 239.77 | 83.34% |
| service many | 8178.27 | 585.72 | 92.84% |
| service prefix | 812.78 | 269.28 | 66.87% |
| service pair | 1507.99 | 257.43 | 82.93% |
| construction dump single 4 | 85399.57 | 65083.98 | 23.79% |
| construction dump split 4 | 117284.99 | 93221.03 | 20.52% |
| relative dump single 4 | 89442.05 | 69291.50 | 22.53% |
| relative dump split 4 | 117176.76 | 99757.32 | 14.87% |
| construction dump single 64 | 968697.94 | 659765.62 | 31.89% |
| construction dump split 64 | 1066151.06 | 730619.75 | 31.47% |
| relative dump single 64 | 987270.81 | 654898.44 | 33.67% |
| relative dump split 64 | 1080145.81 | 736286.44 | 31.83% |
| construction dump single 256 | 3816229.25 | 2542281.25 | 33.38% |
| construction dump split 256 | 4146406.25 | 2799770.75 | 32.48% |
| relative dump single 256 | 3883239.50 | 2549468.75 | 34.35% |
| relative dump split 256 | 4199156.25 | 2798385.25 | 33.36% |

### First dump with dynamic factories

Each persistent PHP-FPM worker registered services, compiled a fresh builder and dumped it once per request. The ranges cover shared and unshared services, single and split containers and both preload modes. Each configuration used 192 requests after warmup. Positive numbers indicate savings against pinned PHP, except in the final column which compares with the previous extension.

| Target directory | Services | Total time saved | Total CPU saved | First dump time saved | First dump vs previous |
| --- | ---: | ---: | ---: | ---: | ---: |
| Off | 4 | -3.23% to 12.89% | 1.92% to 13.06% | -14.18% to -6.30% | -3.60% to 1.45% |
| Off | 8 | 3.57% to 17.47% | 4.70% to 12.09% | -5.54% to -1.09% | -2.97% to -0.04% |
| Off | 16 | 8.07% to 13.84% | 7.11% to 12.60% | 5.09% to 8.47% | -1.82% to 0.98% |
| Off | 64 | 13.12% to 20.66% | 12.55% to 18.75% | 21.82% to 25.44% | 2.18% to 4.14% |
| On | 4 | 6.87% to 10.72% | 7.18% to 9.50% | -13.56% to -8.17% | -1.95% to 0.06% |
| On | 8 | 8.01% to 10.84% | 8.24% to 10.63% | -5.25% to -0.13% | -2.17% to 0.55% |
| On | 16 | 11.14% to 13.56% | 11.19% to 12.41% | 7.12% to 10.46% | -1.11% to 2.13% |
| On | 64 | 16.35% to 17.67% | 15.99% to 17.40% | 23.21% to 26.90% | 1.79% to 4.22% |

A separate 384-request run at four services without a target directory saved 6.87% to 9.50% overall. The first dump alone took 6.71% to 11.40% longer against PHP and took 0.20% to 2.09% longer against the previous extension. With a target directory a 128-request repeat saved 4.28% to 12.91% overall at four services and ranged from 0.85% slower to 12.01% faster at eight. In a further comparison of 384 requests per configuration with four services, enabling the statement helper added 3.81 to 6.77 microseconds to the first dump compared with disabling only that helper. The first dump for a small container remains a performance limitation.

## Special factories

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) reuses the [statement writer](src/dependency_injection/instance_statements.rs) for two [special factories](src/dependency_injection/special_factories.rs). The public service definition and the extension entry point are unchanged.

- For `current`, Rust checks that the argument list and its only element are packed arrays. When each has exactly one entry, Rust emits the inner value after ruling out a parameter substitution for the discarded wrapper. With an empty or longer inner list, Rust keeps the function call and the entire argument. Other key layouts use PHP.
- For `Closure::fromCallable`, Rust emits first-class callable syntax for cached literal functions, static method strings and two-string lists. It checks the original argument export and the separate receiver export for a split string. PHP retains lazy proxy generation, object receivers, expressions, overrides, missing values and invalid methods.
- PHP binds the original namespace calls before Rust can reuse them. A string with a method still needs to bind `explode` even after a successful function or list. No PHP value is held beyond the call.

The [argument writer](src/dependency_injection/constructor_arguments.rs) now qualifies names directly in the output buffer. Static calls validate the method once and traverse the class once. Binding performs the same size checks without allocating a temporary class string. A 27-case comparison of constructors, static factories and function factories checked one byte below, at and one byte above the 1 MiB statement limit in both binding and rendering modes. PHP took over above the limit.

### Checking special factories

The [boundary tests](tests/SpecialFactoriesTest.php) exercise changing keys, binary names, argument getters and exceptions. They also passed with the native statement helper disabled. The [integration check](integration/di-special-factories.php) checks independent bindings and executes generated services for the container itself, a function and both static method forms. Returning a constant null expression for `current` in a separate build failed this check and seven unchanged DI tests, including lazy proxy cases, with and without preload.

A separate local comparison exercised 12,288 inputs per configuration on release and debug PHP with ordinary OPcache and with preload and tracing JIT configured. All generated bytes or exception classes and messages matched [pinned PHP](baseline.json). There were 3,552 expected exceptions, 2,632 direct native results for `current` and 2,044 for closures. Traces matched for early and late namespace replacements of `array_keys`, `str_contains` and `explode`, and for a replacement global `sprintf`.

### Measuring special factories

Run the [benchmark](tools/benchmark-json-controller.py) with `--container-special-factories --rounds 31 --iterations 4096` and `--extension` pointing to the release build. The [fixture](benchmarks/di-special-factories.php) compares twelve expressions per factory and twelve dumps of a compiled builder. Every group of four public services selects the container, converts a value to a string or creates a date through either form of a static method. The table shows median nanoseconds on macOS arm64 with PHP 8.5.6 and OPcache. A 21-round run at 2,048 iterations also saved time in all cases. Both local Composer installations produced identical bytes across backends, with and without preload.

A separate CPU comparison over 15 rounds of 4,096 calls with and without preload measured the change from the previous extension. The `current` cases saved 68.32% to 93.06% and closures saved 44.10% to 81.08%. Against the initial prototype, writing class names directly saved 10.28% to 30.99% for closures. The `current` cases ranged from 3.82% slower to 13.61% faster in this 11-round comparison. The first dump of four or eight services ranged from 1.03% slower to 3.58% faster. A 13-round check of the earlier instance statement and function call benchmarks at 2,048 iterations saved time in all 60 cases against PHP.

| Case | PHP ns | Extension ns | Time saved |
| --- | ---: | ---: | ---: |
| current single | 958.16 | 199.20 | 79.21% |
| current empty | 950.89 | 192.03 | 79.81% |
| current multiple | 1563.72 | 250.48 | 83.98% |
| current nested | 4304.01 | 360.35 | 91.63% |
| current variable | 687.36 | 211.31 | 69.26% |
| current minimum | 919.46 | 182.29 | 80.17% |
| current binary | 1068.02 | 189.32 | 82.27% |
| current boolean | 946.96 | 197.26 | 79.17% |
| current nil | 948.91 | 200.12 | 78.91% |
| current text | 1071.55 | 198.17 | 81.51% |
| current many | 16199.30 | 651.99 | 95.98% |
| current prefix | 1012.27 | 271.93 | 73.14% |
| closure plain | 1144.54 | 200.00 | 82.53% |
| closure qualified | 1118.25 | 192.04 | 82.83% |
| closure relative | 1191.83 | 202.89 | 82.98% |
| closure static | 1421.18 | 244.80 | 82.77% |
| closure leading | 1443.40 | 226.04 | 84.34% |
| closure pair | 1933.41 | 259.93 | 86.56% |
| closure root | 1862.53 | 249.57 | 86.60% |
| closure binary | 1829.04 | 237.34 | 87.02% |
| closure function | 1121.56 | 185.10 | 83.50% |
| closure long | 1689.02 | 732.07 | 56.66% |
| closure prefix | 1177.77 | 218.88 | 81.42% |
| closure current | 1153.49 | 201.38 | 82.54% |
| construction dump single 4 | 57825.04 | 48562.99 | 16.02% |
| construction dump split 4 | 83932.62 | 71475.10 | 14.84% |
| relative dump single 4 | 61098.79 | 51443.04 | 15.80% |
| relative dump split 4 | 86315.59 | 76524.58 | 11.34% |
| construction dump single 64 | 722398.44 | 530385.38 | 26.58% |
| construction dump split 64 | 829031.25 | 610552.06 | 26.35% |
| relative dump single 64 | 740041.62 | 534833.31 | 27.73% |
| relative dump split 64 | 830880.25 | 617010.38 | 25.74% |
| construction dump single 256 | 2870573.00 | 2086385.50 | 27.32% |
| construction dump split 256 | 3200197.75 | 2384343.75 | 25.49% |
| relative dump single 256 | 2920416.75 | 2098395.75 | 28.15% |
| relative dump split 256 | 3226677.00 | 2355812.50 | 26.99% |

### First dump with special factories

Each persistent PHP-FPM worker registered services, compiled a fresh builder and dumped it once per request. The ranges cover shared and unshared services, single and split containers and both preload modes. Each configuration used 192 requests after warmup. Positive numbers indicate savings against pinned PHP, except in the final column which compares with the previous extension.

| Target directory | Services | Total time saved | Total CPU saved | First dump time saved | First dump vs previous |
| --- | ---: | ---: | ---: | ---: | ---: |
| Off | 4 | 4.24% to 11.56% | 3.74% to 9.91% | -20.49% to -7.72% | -0.73% to 0.41% |
| Off | 8 | 4.09% to 10.21% | 6.69% to 9.95% | -12.94% to -4.57% | -1.25% to 0.77% |
| Off | 16 | 7.36% to 14.43% | 8.66% to 10.65% | -0.37% to 5.05% | -0.64% to 3.28% |
| Off | 64 | 12.47% to 20.41% | 11.87% to 14.29% | 14.53% to 20.00% | 4.68% to 7.81% |
| On | 4 | 7.47% to 9.05% | 7.34% to 8.59% | -17.21% to -10.91% | -2.19% to 0.08% |
| On | 8 | 5.55% to 8.91% | 6.38% to 9.65% | -9.44% to -5.08% | -2.44% to 0.64% |
| On | 16 | 9.22% to 11.14% | 9.38% to 10.85% | 0.90% to 3.88% | -0.51% to 2.73% |
| On | 64 | 12.80% to 13.80% | 12.73% to 13.50% | 16.21% to 20.56% | 5.48% to 7.23% |

A separate 384-request run at four services without a target directory saved 7.88% to 9.52% overall. The first dump alone took 8.08% to 14.69% longer against PHP and ranged from 2.33% slower to 0.67% faster against the previous extension. With a target directory a 128-request repeat saved 5.39% to 8.53% overall at four services and saved 4.80% to 9.04% at eight. Small first dumps remain a performance limitation.

## Function calls

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) now asks the [statement writer](src/dependency_injection/instance_statements.rs) to emit ordinary PHP function factories. The writer qualifies a cached literal name and reuses the constructor argument traversal and prefix handling. Each call reads the live definition. PHP retains the first export, custom getters, the special `current` branch, expression factories, placeholders, invalid names and closure conversion.

Function factories track the name check and the argument join independently. The first successful PHP call with a nonempty list establishes the binding for `implode`, even when a constructor, static factory or zero-argument function already ran. Namespace overrides, missing builtins and active observers can keep the operation in PHP.

A [string configurator](src/dependency_injection/function_calls.rs) keeps its original spelling, including the absence of a leading backslash. Rust copies the name and variable into one Zend allocation with an explicit terminator. The bridge verifies the global `sprintf` implementation. Inputs longer than 65,536 bytes use PHP. Removing a static availability flag let OPcache simplify the guard and eliminated small regressions seen in the first prototype.

### Checking function calls

The [boundary tests](tests/FunctionCallsTest.php) exercise live mutations, qualification, named arguments, special factories, binary strings, getter overrides and invalid names. They also passed with both helpers disabled. The [integration check](integration/di-function-calls.php) verifies independent bindings and executes the generated container. Replacing one newline in the configurator output of an isolated build failed this check and five unchanged DI tests in both preload modes.

A local comparison exercised 12,288 combinations per configuration on release and debug PHP, with ordinary OPcache and with preload and tracing JIT configured. Every output or exception class and message matched [pinned PHP](baseline.json), including 3,552 exceptions. Direct probes returned 5,376 native factory statements and 9,216 native configurator strings. Traces agreed for early and late namespace overrides and a replacement global `sprintf`.

### Measuring function calls

Run the [benchmark](tools/benchmark-json-controller.py) with `--container-function-calls --rounds 31 --iterations 4096` and `--extension` pointing to the release build. The [fixture](benchmarks/di-function-calls.php) measures factory statements, string configurators and complete dumps from a compiled builder. Half the services have a configurator. The table gives median nanoseconds on macOS arm64 with PHP 8.5.6 and OPcache. An independent run of 21 rounds at 2,048 iterations also saved time in all 36 cases. Both local Composer installations produced identical bytes across the two backends with and without preloading.

In a separate 15-round CPU comparison at 4,096 calls per sample, with and without preload, factory statements saved 47.24% to 76.75% and configurators saved 7.46% to 11.87% against the previous extension.

| Case | PHP ns | Extension ns | Time saved |
| --- | ---: | ---: | ---: |
| factory plain | 691.00 | 199.64 | 71.11% |
| factory qualified | 963.48 | 208.61 | 78.35% |
| factory relative | 1289.17 | 227.35 | 82.37% |
| factory binary | 1020.96 | 201.50 | 80.26% |
| factory scalar | 968.40 | 212.46 | 78.06% |
| factory mixed | 1856.06 | 355.86 | 80.83% |
| factory named | 1383.91 | 253.35 | 81.69% |
| factory nested | 2746.70 | 379.10 | 86.20% |
| factory many | 8354.91 | 604.76 | 92.76% |
| factory prefix | 750.52 | 236.37 | 68.51% |
| factory long | 1369.96 | 833.95 | 39.13% |
| factory variable | 881.29 | 246.29 | 72.05% |
| configure plain | 76.65 | 71.34 | 6.93% |
| configure qualified | 79.37 | 75.61 | 4.73% |
| configure relative | 76.64 | 72.95 | 4.82% |
| configure binary | 76.19 | 71.79 | 5.78% |
| configure scalar | 79.15 | 74.29 | 6.14% |
| configure mixed | 77.54 | 73.64 | 5.03% |
| configure named | 78.90 | 75.46 | 4.36% |
| configure nested | 78.05 | 75.49 | 3.28% |
| configure many | 78.44 | 74.86 | 4.57% |
| configure prefix | 77.88 | 72.63 | 6.74% |
| configure long | 88.08 | 82.13 | 6.76% |
| configure variable | 79.15 | 74.95 | 5.31% |
| construction dump single 4 | 48442.71 | 34440.11 | 28.91% |
| construction dump split 4 | 69272.95 | 54293.79 | 21.62% |
| relative dump single 4 | 50221.03 | 37386.23 | 25.56% |
| relative dump split 4 | 72797.85 | 57178.71 | 21.46% |
| construction dump single 64 | 616166.69 | 393885.44 | 36.07% |
| construction dump split 64 | 702192.69 | 471614.62 | 32.84% |
| relative dump single 64 | 622049.50 | 404291.69 | 35.01% |
| relative dump split 64 | 713031.25 | 477601.56 | 33.02% |
| construction dump single 256 | 2417885.25 | 1556114.50 | 35.64% |
| construction dump split 256 | 2699885.50 | 1845885.50 | 31.63% |
| relative dump single 256 | 2472645.75 | 1565562.50 | 36.68% |
| relative dump split 256 | 2765916.50 | 1829177.00 | 33.87% |

### First dump with function factories

Each persistent PHP-FPM worker registered services, compiled a fresh builder and dumped it once per request. Ranges cover shared and unshared services, single and split containers and both preload modes. Each configuration used 192 requests after warmup. Positive numbers indicate savings against pinned PHP, except in the final column which compares with the previous extension.

| Target directory | Services | Total time saved | Total CPU saved | First dump time saved | First dump vs previous |
| --- | ---: | ---: | ---: | ---: | ---: |
| Off | 4 | -16.48% to 10.16% | -8.08% to 10.45% | -19.29% to -4.55% | -4.01% to 2.15% |
| Off | 8 | 5.53% to 9.05% | 5.86% to 8.85% | -3.83% to 1.76% | -0.20% to 1.58% |
| Off | 16 | 6.63% to 9.33% | 6.31% to 10.08% | 8.05% to 13.20% | 2.80% to 5.49% |
| Off | 64 | 5.63% to 10.49% | 5.75% to 10.31% | 20.54% to 27.00% | 5.09% to 9.10% |
| On | 4 | 7.60% to 9.27% | 7.08% to 8.86% | -12.26% to -3.94% | -2.50% to 1.98% |
| On | 8 | 6.24% to 9.25% | 6.81% to 9.10% | -2.50% to 1.48% | 0.38% to 3.58% |
| On | 16 | 6.93% to 9.87% | 6.70% to 9.67% | 8.83% to 13.82% | 0.23% to 6.18% |
| On | 64 | 8.70% to 9.95% | 8.78% to 9.80% | 23.02% to 28.30% | 5.85% to 8.50% |

Without a target directory the four-service total varied under concurrent work. A 128-request repeat ranged from 6.86% slower to 19.56% faster. In a further 384-request run per configuration after the other suites finished, the total saved 7.70% to 8.43%. The first dump alone took 4.17% to 12.47% longer against PHP and ranged from 1.29% slower to 0.94% faster against the previous extension. With a target directory the separate 128-request run saved 6.87% to 9.54% overall at four services and saved 6.22% to 8.75% at eight. Small first dumps remain a performance limitation.

## Simple root services

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) asks the [Rust planner](src/dependency_injection/simple_roots.rs) whether a service can be constructed without creating temporary variables for dependencies. The planner checks the constructor arguments, factory, properties, method calls and configurator in one traversal. It visits at most 4,096 values and accepts up to 32 levels of nesting.

For ordinary scalar trees Rust distinguishes a direct return from a separate setup phase. PHP retains the order of arguments and getters, emits property writes, setters and configurator calls, and publishes a shared service after setup. The planner checks the registered definition by identity. It delegates custom definitions and builders, references that need assignments, nested services, lazy receivers and reset tracking without setup. Every call checks the live state again.

The first `array_filter` still runs at the original PHP call site. This preserves the effect of a namespace function defined before or after that call. In a four-service PHP-FPM comparison the first prototype left the entire first walk to PHP. Narrowing that work to binding the filter reduced the median construction section from 49.10 to 46.62 microseconds in a single file and from 48.58 to 46.25 in split files. Bypassing all extension availability checks in an isolated experiment gave no comparable improvement. The checks remain in place.

### Checking simple root services

The [boundary tests](tests/SimpleRootsTest.php) cover mutable arguments, references, overrides, withers, resets and factory names. They also passed with the planner disabled. The [integration check](integration/di-simple-roots.php) executes the generated container and verifies setup order and shared identity. Inverting the setup decision in a separate build failed this check and 32 unchanged DI tests with and without preloading.

A local comparison covered 12,288 cases per configuration on release and debug PHP with ordinary OPcache and with preloading and tracing JIT configured. The direct planner classified 360 simple roots and 5,040 roots with setup. It delegated 6,888 cases. The generated code or exception class and message agreed with [pinned PHP](baseline.json) in every case, including 1,536 invalid object arguments. Traces matched for early and late namespace functions and a replacement global `array_filter`.

### Measuring simple root services

Use the [benchmark runner](tools/benchmark-json-controller.py) with `--container-simple-roots --rounds 31 --iterations 4096` and `--extension` pointing to the release build. The [fixture](benchmarks/di-simple-roots.php) compares the inline body, the entire service method and complete container dumps. The table gives median nanoseconds on macOS arm64 with PHP 8.5.6 and OPcache. A separate 21 rounds at 2,048 iterations also saved time in all 36 cases. Both Composer installations produced matching bytes with preloading on and off when the identical Parameter class was loaded from the same path.

A 15-round CPU comparison with and without preload used 512 inline bodies or 256 full service methods per sample. Against the previous extension, inline bodies saved 8.77% to 19.40% and full methods saved 6.29% to 12.55%.

| Case | PHP ns | Extension ns | Time saved |
| --- | ---: | ---: | ---: |
| root plain | 3159.06 | 1899.05 | 39.89% |
| root unshared | 3045.53 | 1773.80 | 41.76% |
| root scalars | 5037.11 | 2161.34 | 57.09% |
| root nested | 6428.79 | 2233.03 | 65.27% |
| root named | 4038.09 | 1971.11 | 51.19% |
| root static | 3740.44 | 1953.29 | 47.78% |
| root function | 3473.47 | 2770.83 | 20.23% |
| root property | 4178.18 | 2505.17 | 40.04% |
| root setter | 4604.78 | 2525.72 | 45.15% |
| root wither | 4765.46 | 2502.73 | 47.48% |
| root configure | 4499.35 | 2530.52 | 43.76% |
| root mixed | 5429.48 | 2694.95 | 50.36% |
| service plain | 6314.86 | 3718.67 | 41.11% |
| service unshared | 6777.43 | 3889.65 | 42.61% |
| service scalars | 8200.44 | 4034.59 | 50.80% |
| service nested | 9981.69 | 4098.55 | 58.94% |
| service named | 7347.09 | 3802.41 | 48.25% |
| service static | 7231.20 | 3858.40 | 46.64% |
| service function | 6545.98 | 4757.16 | 27.33% |
| service property | 7170.25 | 4389.97 | 38.78% |
| service setter | 7912.11 | 4425.29 | 44.07% |
| service wither | 7970.29 | 4419.92 | 44.55% |
| service configure | 7912.44 | 4439.45 | 43.89% |
| service mixed | 9046.88 | 4723.47 | 47.79% |
| construction dump single 4 | 66858.23 | 47298.01 | 29.26% |
| construction dump split 4 | 95339.19 | 70494.14 | 26.06% |
| relative dump single 4 | 67630.70 | 54780.43 | 19.00% |
| relative dump split 4 | 102069.82 | 80739.91 | 20.90% |
| construction dump single 64 | 825096.31 | 509315.06 | 38.27% |
| construction dump split 64 | 884640.62 | 587403.62 | 33.60% |
| relative dump single 64 | 884862.00 | 529763.00 | 40.13% |
| relative dump split 64 | 953794.25 | 614046.88 | 35.62% |
| construction dump single 256 | 3193885.50 | 1997979.25 | 37.44% |
| construction dump split 256 | 3432916.75 | 2382364.50 | 30.60% |
| relative dump single 256 | 3293604.00 | 2378052.25 | 27.80% |
| relative dump split 256 | 3711229.00 | 2561937.50 | 30.97% |

### First dump after planning root services

Each persistent PHP-FPM worker registered services, compiled a fresh builder and dumped it once per request. The ranges cover shared and unshared services, single and split containers and both preload modes. Each configuration used 192 requests after warmup. Positive numbers indicate savings against pinned PHP, except in the final column which compares with the previous extension.

| Target directory | Services | Total time saved | Total CPU saved | First dump time saved | First dump vs previous |
| --- | ---: | ---: | ---: | ---: | ---: |
| Off | 4 | 2.40% to 13.41% | 3.64% to 10.36% | -19.27% to -7.95% | -1.85% to 3.78% |
| Off | 8 | 8.79% to 16.69% | 8.90% to 12.26% | -6.91% to -2.76% | -2.14% to 3.98% |
| Off | 16 | 8.19% to 13.72% | 8.42% to 12.51% | 2.36% to 8.02% | 0.13% to 3.40% |
| Off | 64 | 14.15% to 17.90% | 15.17% to 17.26% | 17.63% to 25.13% | 0.65% to 5.22% |
| On | 4 | 6.95% to 11.97% | 6.26% to 10.22% | -17.50% to -8.65% | -2.44% to 3.20% |
| On | 8 | 8.06% to 12.88% | 8.63% to 11.16% | -5.31% to -1.09% | -1.45% to 6.56% |
| On | 16 | 10.27% to 15.24% | 8.21% to 12.24% | 4.08% to 8.64% | -0.43% to 4.83% |
| On | 64 | 13.11% to 18.80% | 13.68% to 18.56% | 18.73% to 24.43% | -1.04% to 6.26% |

In a separate 128-request repeat with a directory, the full build saved 7.80% to 14.99% at four services and saved 7.11% to 11.72% at eight. The first dump alone took 8.99% to 13.77% longer and took 1.30% to 5.84% longer, respectively. The performance gate remains open.

## Relative paths

When a dump specifies an output file, [PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) builds a pattern for the target directory. The [Rust matcher](src/dependency_injection/relative_paths.rs) accepts the POSIX pattern with a literal root and up to six nested optional parts. It scans bytes for the first eligible separator, giving `file://` priority over its colon. Greedy matches include partial components, so a directory ending in `cache` also matches the start of `cached`.

PHP runs the first regular expression and exports new fragments, including environment placeholders. Rust uses the current dump's cached fragments to assemble the remaining expressions. Splitting the container adds one level to parent paths. Each substring call site binds in PHP before Rust can skip it. A changed pattern or depth, custom functions, nonstandard PCRE limits, a pending PCRE error and Windows paths use PHP. Starting or finishing a dump clears its directory plan.

Constructor and factory statements can now use cached literals with a target directory. Matching paths, including nested array keys, return to the exporter even when the raw string appears in the cache.

### Checking relative paths

The [boundary tests](tests/RelativePathsTest.php) cover reuse, changing directories, binary strings, file URIs, mixed separators and stale keys. They pass with PHP, with the extension and with the native exporter disabled. Reversing the split-file decision in a separate build failed the [integration check](integration/di-relative-paths.php) and three original Symfony tests in both preload configurations.

Each of four configurations covered 12,288 inputs with three export attempts per input. Rust returned 35,543 strings directly. The resulting expressions and constructor bodies matched [pinned PHP](baseline.json) on release and debug PHP, normally and with preloading and tracing JIT configured. Separate comparisons verified calls to early and late namespace functions and a user-defined global `sprintf`.

### Measuring relative paths

Use the [benchmark runner](tools/benchmark-json-controller.py) with `--container-relative-paths --rounds 31 --iterations 4096` and `--extension` pointing to the release build. The [fixture](benchmarks/di-relative-paths.php) measures warmed path expressions and service statements followed by complete dumps. Both Composer installations produced matching output bytes with preload on and off when using the same path for the identical Parameter class.

The table gives median nanoseconds on macOS arm64 with PHP 8.5.6 and OPcache. All 36 cases saved time in both series, including a separate 21 rounds at 2,048 iterations. In a 15-round CPU comparison with and without preload, path expressions saved 30.30% to 66.72% and statements saved 68.02% to 87.70% against the previous extension with a target directory.

| Case | PHP ns | Extension ns | Time saved |
| --- | ---: | ---: | ---: |
| path class | 135.42 | 85.10 | 37.15% |
| path plain | 135.67 | 83.77 | 38.25% |
| path outside | 143.31 | 99.10 | 30.85% |
| path exact | 268.61 | 104.61 | 61.05% |
| path parent | 276.34 | 100.63 | 63.59% |
| path root | 248.47 | 96.24 | 61.27% |
| path file | 389.92 | 157.17 | 59.69% |
| path uri | 505.83 | 171.47 | 66.10% |
| path list | 499.78 | 174.05 | 65.17% |
| path sibling | 399.40 | 153.86 | 61.48% |
| path prefix | 410.75 | 154.30 | 62.43% |
| path binary | 533.94 | 174.09 | 67.39% |
| statement plain | 883.97 | 220.19 | 75.09% |
| statement inline | 816.57 | 202.75 | 75.17% |
| statement nested | 2781.40 | 396.70 | 85.74% |
| statement scalars | 2506.42 | 397.46 | 84.14% |
| statement named | 2083.59 | 306.15 | 85.31% |
| statement strings | 2290.50 | 292.59 | 87.23% |
| statement empty factory | 951.93 | 253.94 | 73.32% |
| statement static | 1770.21 | 296.63 | 83.24% |
| statement named factory | 1957.45 | 473.34 | 75.82% |
| statement wide | 9297.19 | 682.56 | 92.66% |
| statement prefix | 952.21 | 273.46 | 71.28% |
| statement variable | 1092.55 | 284.46 | 73.96% |
| construction dump single 4 | 58926.92 | 47504.23 | 19.38% |
| construction dump split 4 | 81277.83 | 65599.61 | 19.29% |
| relative dump single 4 | 62011.88 | 53644.04 | 13.49% |
| relative dump split 4 | 86057.29 | 72782.06 | 15.43% |
| construction dump single 64 | 737882.81 | 502028.62 | 31.96% |
| construction dump split 64 | 820575.50 | 597825.56 | 27.15% |
| relative dump single 64 | 766140.62 | 559039.06 | 27.03% |
| relative dump split 64 | 870445.31 | 633877.62 | 27.18% |
| construction dump single 256 | 2888906.25 | 2024635.50 | 29.92% |
| construction dump split 256 | 3292573.00 | 2273583.25 | 30.95% |
| relative dump single 256 | 2975708.25 | 2142125.00 | 28.01% |
| relative dump split 256 | 3316187.50 | 2497052.00 | 24.70% |

### First dump with relative paths

One persistent PHP-FPM worker per backend registered services, compiled a new builder and dumped it once per request. Each measurement used 192 requests after warmup. The ranges cover single and split containers, shared and unshared services, with and without preload. Savings compare with pinned PHP except in the last column, which compares with the previous extension. Negative values indicate a slowdown.

| Target directory | Services | Total time saved | Total CPU saved | First dump time saved | First dump vs previous |
| --- | ---: | ---: | ---: | ---: | ---: |
| Off | 4 | 7.11% to 9.98% | 6.72% to 9.70% | -15.93% to -8.84% | -1.88% to 0.22% |
| Off | 8 | 7.04% to 10.69% | 6.76% to 10.70% | -8.96% to -2.31% | -1.06% to 1.00% |
| Off | 16 | 9.37% to 12.40% | 8.89% to 12.18% | 1.55% to 6.06% | -1.67% to 1.06% |
| Off | 64 | 14.39% to 16.87% | 15.07% to 16.84% | 16.66% to 18.77% | -1.62% to -0.05% |
| On | 4 | 6.51% to 9.61% | 6.98% to 9.19% | -16.84% to -9.40% | -4.69% to -0.39% |
| On | 8 | 6.58% to 9.76% | 6.62% to 10.39% | -8.91% to -3.86% | -4.18% to 1.91% |
| On | 16 | 8.71% to 14.24% | 10.02% to 12.48% | 2.87% to 4.38% | -0.58% to 2.36% |
| On | 64 | 14.81% to 18.56% | 14.55% to 17.75% | 17.79% to 21.47% | 4.25% to 11.07% |

The initial 96-request run with a directory saved 6.14% to 15.24% on the first dump of 64 services against the previous extension. At four services the first dump took 11.35% to 18.76% longer against PHP. Without a directory, the initial eight-service run ranged from 11.80% slower to 10.77% faster end to end. The longer run above repeats this case. Setup costs still affect small containers, so the performance gate remains open.

## Instance statements

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) can build an ordinary constructor or static factory statement with one [Rust writer](src/dependency_injection/instance_statements.rs). It combines the prefix, a cached class name, the method, positional and named arguments, and the closing parentheses. The argument writer also serves setup methods. A single pass fills the PHP array that carries the preceding sharing decision.

The writer counts parentheses in the entire prefix, including quoted bytes. The empty string and `0` produce expressions without a terminator. A negative count goes back to PHP so that the original exception occurs before the first getter. The first call for each supported shape runs the original PHP functions to preserve namespace binding. A factory that has never received arguments still needs to bind its first join operation.

PHP retains first exports, paths that depend on a target directory, ghosts, service locators, custom getters, callable objects, expressions and callbacks. An argument callback can change the factory before the dumper reads it. Rejected calls leave their partial output private.

### Checking instance statements

The [boundary tests](tests/InstanceStatementsTest.php) cover binary prefixes, named and sparse keys, live references, parameter substitution, getter order and callback mutations. They passed with and without the extension and with just the new function disabled. The [integration check](integration/di-instance-statements.php) verifies first use, repeated dumps, ordinary constructors, changed factories and delegation. Adding one extra space after `new` in a separate extension build failed 43 original DI tests and the integration check in each preload configuration.

A local matrix ran 12,288 input combinations twice per configuration on release and debug PHP, normally and with preload and tracing JIT configured. Each configuration yielded 9,660 direct native strings across 24,576 attempts. Generated code and exceptions matched [pinned PHP](baseline.json) with the extension loaded and unloaded. Separate comparisons checked namespace functions declared early and late, and a user-defined global `str_repeat`.

### Measuring instance statements

Run the [comparison tool](tools/benchmark-json-controller.py) with `--container-instance-statements --rounds 31 --iterations 4096` and `--extension` pointing to the release build. The [fixture](benchmarks/di-instance-statements.php) measures the generator and repeated dumps with and without a directory for relative paths. In the relative cases PHP still handles path-sensitive exports, so the comparison covers the combined dumper. The figures are median nanoseconds on macOS arm64 with PHP 8.5.6 and OPcache. All 24 cases also saved time in a separate 21-round run at 2,048 iterations.

The cross-check compared all 24 outputs byte for byte under both Composer installations with preload off and on. The two checkouts embed different paths to `Parameter.php` in their generated includes. For that comparison both processes loaded the identical service class from the same path after verifying its source bytes. Each process still used its own container builder and dumper.

| Case | Pinned PHP | Extension | Time saved |
| --- | ---: | ---: | ---: |
| statement plain | 839.22 | 238.10 | 71.63% |
| statement inline | 750.98 | 214.51 | 71.44% |
| statement nested | 2703.46 | 421.03 | 84.43% |
| statement scalars | 2453.30 | 426.20 | 82.63% |
| statement named | 1979.01 | 321.25 | 83.77% |
| statement strings | 2086.90 | 302.78 | 85.49% |
| statement empty factory | 925.37 | 273.03 | 70.50% |
| statement static | 1674.54 | 307.81 | 81.62% |
| statement named factory | 1849.85 | 471.18 | 74.53% |
| statement wide | 9748.02 | 717.11 | 92.64% |
| statement prefix | 891.48 | 270.87 | 69.62% |
| statement variable | 1026.39 | 281.70 | 72.55% |
| construction dump single 4 | 62054.52 | 48502.11 | 21.84% |
| construction dump split 4 | 86302.57 | 67922.69 | 21.30% |
| relative dump single 4 | 64172.69 | 55406.90 | 13.66% |
| relative dump split 4 | 91536.46 | 75227.70 | 17.82% |
| construction dump single 64 | 751437.50 | 524007.81 | 30.27% |
| construction dump split 64 | 848354.12 | 617817.69 | 27.17% |
| relative dump single 64 | 795145.81 | 668796.88 | 15.89% |
| relative dump split 64 | 890356.75 | 764752.62 | 14.11% |
| construction dump single 256 | 3077541.75 | 2055291.75 | 33.22% |
| construction dump split 256 | 3314197.75 | 2349291.75 | 29.11% |
| relative dump single 256 | 3062062.50 | 2707500.00 | 11.58% |
| relative dump split 256 | 3438604.25 | 2933614.75 | 14.69% |

A 15-round CPU comparison with and without preload measured both the 12 statements and 12 calls to the outer service generator. Against the previous extension (`552bf9833c`) the statements saved 6.12% to 57.49%. The outer generator ranged from 1.45% slower to 31.45% faster. The lazy service ranged from 1.45% slower to 2.78% faster against the previous extension and saved 9.39% to 10.03% against pinned PHP.

The first prototype took 82.39% to 82.62% longer on the prefix with 32 open parentheses and took 2.90% to 4.62% longer on a long escaped service ID against the previous extension. Counting the two bytes separately, reserving the fixed output once and writing all closing parentheses together reduced both costs. The final build saved 22.78% to 25.38% on the prefix and saved 2.71% to 7.52% on the long ID.

### First dump with native statements

PHP-FPM comparisons used one persistent worker per backend, a warmup request and 96 measured requests per configuration. Each request registered services, compiled a fresh builder and dumped it once. The ranges cover shared and unshared services, single and split files, and preload on and off. Positive numbers indicate savings against pinned PHP, except in the last column which compares with the previous extension.

| Services | Full build elapsed time saved | Full build CPU saved | First dump time saved | First dump vs previous |
| ---: | ---: | ---: | ---: | ---: |
| 2 | 6.68% to 9.77% | 6.83% to 9.59% | -23.23% to -11.85% | -4.65% to -0.23% |
| 4 | 4.98% to 14.19% | 5.61% to 11.48% | -16.50% to -5.64% | -3.77% to 2.96% |
| 8 | 9.03% to 14.18% | 8.82% to 13.08% | -9.56% to -0.53% | -2.80% to 1.95% |
| 16 | 6.61% to 13.10% | 6.64% to 13.23% | 2.38% to 7.16% | -1.91% to 1.70% |
| 32 | 12.18% to 15.34% | 11.96% to 14.54% | 10.40% to 14.74% | -1.21% to 1.88% |
| 64 | 14.80% to 17.66% | 15.13% to 17.48% | 16.94% to 20.93% | 0.80% to 4.61% |

The 96-request repeat at four services saved 6.80% to 10.41% end to end while the isolated dump took 8.20% to 19.10% longer. At 64 services the complete build saved 15.30% to 17.70% and the isolated dump saved 16.98% to 19.74%.

The first dump alone still takes longer at two, four and eight services. Instrumenting four services showed about 11 extra microseconds in instance generation against PHP and about 4 to 5 against the previous extension. An experiment that reused a prior check saved less than one microsecond in that section. The performance gate remains open.

## Instance sharing

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) asks [Rust](src/dependency_injection/instance_sharing.rs) how to assign a constructor or factory result. A simple shared service can return directly into its public or private slot. A cycle or pending setup requires a local variable. A wither can replace the object, so the dumper defers publication. Proxies, unshared services and private services used once skip early publication.

Sharing comes from the inline definition. Visibility comes from the registered definition. The dumper checks the graph again after argument resolution because a callback can add or remove a cycle. In a cycle, the guard reuses an instance that a reentrant factory published during construction. Only the final method row stays alive across construction, as in the PHP loop.

PHP calls the proxy dumper first and binds the original export functions on first use. PHP also handles custom definitions, missing registrations, method rows that can invoke user code, and IDs containing a newline or NUL or exceeding 4,096 bytes. The guard defers to PHP if the global formatter is missing or user-defined.

### Checking instance sharing

The [boundary tests](tests/InstanceSharingTest.php) cover changed visibility, numeric IDs, missing definitions, getter order, argument callbacks and object lifetime. The [integration check](integration/di-instance-sharing.php) exercises repeated dumps, cycles, sparse method rows, referenced wither flags and direct native calls. A separate build that dropped the shared assignment on a direct return failed 52 original tests and this integration check with preload off and on.

Local comparisons covered 12,288 combinations of IDs, method rows, flags, visibility, sharing and cycles. The native selector handled 9,984 plans and delegated 2,304. Generated code matched [pinned PHP](baseline.json) with the extension enabled and disabled. Runs used release and debug PHP, both normally and with preload and tracing JIT configured. Separate checks matched callback traces when namespace functions appeared before or after the first export and when a user function replaced the global formatter.

### Measuring instance sharing

Run the [benchmark tool](tools/benchmark-json-controller.py) with `--container-instance-sharing --rounds 31 --iterations 4096` and `--extension` pointing to the release build. The [fixture](benchmarks/di-instance-sharing.php) measures the real instance generator and whole dumps in one file or split files. The table gives median nanoseconds on macOS arm64 with PHP 8.5.6 and OPcache. A second series of 21 rounds at 2,048 iterations also saved time on all 18 cases.

| Case | Pinned PHP | Extension | Time saved |
| --- | ---: | ---: | ---: |
| instance public | 1635.42 | 1035.59 | 36.68% |
| instance private | 1624.90 | 1031.94 | 36.49% |
| instance unshared | 1559.42 | 962.01 | 38.31% |
| instance single | 1573.01 | 962.18 | 38.83% |
| instance withers | 1656.89 | 994.98 | 39.95% |
| instance setters | 1694.15 | 1056.63 | 37.63% |
| instance circular | 1727.60 | 1113.59 | 35.54% |
| instance private cycle | 1728.63 | 1113.49 | 35.59% |
| instance wither cycle | 1659.53 | 994.84 | 40.05% |
| instance factory | 2517.55 | 1439.33 | 42.83% |
| instance long id | 2069.77 | 1560.02 | 24.63% |
| instance lazy | 1439.92 | 1276.59 | 11.34% |
| sharing dump single 4 | 63793.95 | 46939.62 | 26.42% |
| sharing dump split 4 | 90366.21 | 70860.35 | 21.59% |
| sharing dump single 64 | 776500.00 | 589442.69 | 24.09% |
| sharing dump split 64 | 861263.00 | 671684.88 | 22.01% |
| sharing dump single 256 | 3040343.75 | 2336823.00 | 23.14% |
| sharing dump split 256 | 3400093.75 | 2613812.50 | 23.13% |

A separate 15-round comparison of process CPU time checked the generated bytes for all 12 instance cases with preload off and on. The current build saved 11.16% to 43.80% against pinned PHP and saved 3.30% to 12.17% against the previous extension (`d5ff4e85a3`). An initial implementation repeated proxy selection and took 6.83% to 7.86% longer on lazy services. Passing the live proxy decision into the selector saved 4.91% to 4.94% on that case.

### First dump after instance selection

Each PHP-FPM worker served a warmup request and 96 measured requests per configuration. Each request registered services, compiled a fresh builder and dumped it once. The comparison checked generated output and resource lists. Ranges cover shared and unshared public services, single and split files, and preload off and on. Positive values mean less time than pinned PHP, except the final column which compares with the previous extension.

| Services | Full build elapsed time saved | Full build CPU saved | First dump time saved | First dump vs previous |
| ---: | ---: | ---: | ---: | ---: |
| 2 | 7.90% to 10.81% | 7.74% to 9.21% | -18.61% to -9.54% | -2.02% to 1.49% |
| 4 | 7.27% to 10.11% | 6.45% to 10.31% | -16.13% to -5.32% | -0.94% to 3.86% |
| 8 | 5.67% to 13.03% | 6.11% to 12.23% | -6.55% to -1.02% | -1.58% to 1.16% |
| 16 | 8.57% to 13.30% | 8.52% to 12.83% | 3.02% to 5.19% | -0.58% to 2.75% |
| 32 | 10.69% to 16.61% | 9.70% to 15.35% | 7.93% to 12.60% | -1.68% to 2.51% |
| 64 | 8.62% to 20.05% | 13.41% to 17.06% | 16.29% to 18.19% | -0.73% to 2.26% |

The 96-request repeat at four services saved 6.46% to 10.54% end to end while the isolated dump took 6.06% to 14.05% longer. At 64 services the complete build saved 15.14% to 17.19% and the isolated dump saved 16.11% to 19.19%.

The first isolated dump still costs more at two, four and eight services. In a separate instrumented run with four services, the section generating instance code took about 5 to 6 microseconds longer than pinned PHP across the four services. Includes and service maps also contributed to the difference. The small-container performance gate remains open.

## Proxy candidates

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) uses the [Rust selector](src/dependency_injection/proxy_candidates.rs) when deciding whether to call the configured proxy dumper. On one definition, the selector checks the lazy flag and excludes exactly `['Closure', 'fromCallable']`. Key type, insertion order, case and reference contents matter. The [adapter](src/dependency_injection.rs) reads the two live slots even when an earlier key has been removed. It leaves the PHP array cursor untouched.

For a whole table the selector reports how many leading definitions can be skipped. When all are eager or exempt there is no second pass. For a mixed table PHP resumes at the first possible callback and checks each remaining definition in turn. A custom dumper can change the next service, retain the ghost flag by reference or change its type. PHP resets the flag even for an eager service and checks invalid values at the original typed method. Numeric service IDs, custom getters, uninitialized objects and active observers retain the PHP call path. The [Zend bridge](src/zend_bridge.c) borrows fields only for the duration of a call.

### Checking proxy selection

The [boundary tests](tests/ProxyCandidatesTest.php) cover the disabled dumper, live references, callbacks that enable a later service, factory order, getter exceptions and retained flags. They passed with PHP alone, the extension and the individual native function disabled, both with and without preload and tracing JIT on release and debug PHP. An additional comparison of seven retained values reproduced the three resets and four type errors in pinned PHP. The [integration check](integration/di-proxy-candidates.php) verifies the native decisions, sparse keys and an untouched lazy object. In a separate build that classified all lazy services as eager, the integration check and 16 original DI tests failed with and without preload.

Each of four additional runs covered 10,240 combinations of factory shape, values, references and lazy state on release and debug PHP. Earlier code delegated 512 cases involving removed keys. The final selector handled all 10,240 directly in each run. Returned definitions, ghost flags and callback counts matched pinned PHP. The [cached controller](tools/test-cached-controller.py) also matched across four cache phases and four sequences of PHP and native processes with Doctrine, Twig and SQLite, with preload both off and on.

### Measuring proxy selection

Run the [comparison](tools/benchmark-json-controller.py) with `--container-proxy-candidates --rounds 31 --iterations 4096` and `--extension` pointing to the release build. The [workload](benchmarks/di-proxy-candidates.php) binds closures to the actual private methods. It checks the selected object, the flag and callback counts. The complete dumps use the default proxy dumper, a lazy service in every eight starting at index three, a fixed build time and both file layouts.

All 27 comparisons passed on macOS arm64 with PHP 8.5.6 and CLI OPcache. A first run used 21 rounds and 2,048 iterations. The table gives median nanoseconds per operation from the longer run, compared with [pinned PHP](baseline.json). The individual checks saved 9.51% to 29.83%, scans saved 12.13% to 88.13% and complete dumps saved 14.78% to 18.69%.

| Operation | PHP ns | Extension ns | Time saved |
| --- | ---: | ---: | ---: |
| candidate plain | 64.50 | 50.63 | 21.51% |
| candidate factory | 72.12 | 50.61 | 29.83% |
| candidate closure | 63.58 | 55.20 | 13.18% |
| candidate lazy | 137.10 | 124.06 | 9.51% |
| candidate near | 147.02 | 128.58 | 12.54% |
| scan eager 1 | 146.89 | 102.17 | 30.45% |
| scan closure 1 | 155.93 | 106.70 | 31.57% |
| scan late 1 | 473.00 | 415.18 | 12.22% |
| scan early 1 | 471.82 | 414.60 | 12.13% |
| scan eager 4 | 376.20 | 114.59 | 69.54% |
| scan closure 4 | 390.64 | 119.41 | 69.43% |
| scan late 4 | 698.75 | 528.63 | 24.35% |
| scan early 4 | 716.48 | 606.16 | 15.40% |
| scan eager 64 | 4717.61 | 614.26 | 86.98% |
| scan closure 64 | 4734.38 | 623.21 | 86.84% |
| scan late 64 | 5066.24 | 2053.71 | 59.46% |
| scan early 64 | 5053.39 | 3472.82 | 31.28% |
| scan eager 256 | 18716.80 | 2226.56 | 88.10% |
| scan closure 256 | 18823.56 | 2234.38 | 88.13% |
| scan late 256 | 19125.66 | 6976.56 | 63.52% |
| scan early 256 | 19274.09 | 12667.31 | 34.28% |
| proxy dump single 4 | 70353.68 | 59469.73 | 15.47% |
| proxy dump split 4 | 90990.39 | 77539.88 | 14.78% |
| proxy dump single 64 | 701898.44 | 574080.75 | 18.21% |
| proxy dump split 64 | 792510.44 | 649369.81 | 18.06% |
| proxy dump single 256 | 2740708.25 | 2228458.50 | 18.69% |
| proxy dump split 256 | 3057343.75 | 2533343.75 | 17.14% |

An early implementation only answered whether the table contained a possible proxy. With one lazy service at the end of 64 entries, checking the table again took 7.59% to 8.57% longer in CPU time than pinned PHP over seven rounds. Returning the length of the leading group and checking later services individually saved 55.50% to 55.83% in that case on the final build. Over 15 rounds with preload off and on, the five individual checks saved 10.57% to 29.35% and the 16 scans saved 5.39% to 88.13% in CPU time. Against the preceding extension, they saved 10.49% to 29.29% and saved 5.73% to 88.13%, respectively.

For the first dump in a request, three PHP-FPM workers alternated pinned PHP, the preceding extension and this build. Each fixture used 96 observations per implementation with identical generated output. The ranges cover both file layouts, public and unshared services and preload off and on. Full build includes setup, compilation and the first dump. Negative savings mean a slowdown. The last column compares the dump alone to the preceding extension.

| Services | Full build elapsed time saved | Full build CPU saved | First dump time saved | First dump vs previous |
| ---: | ---: | ---: | ---: | ---: |
| 2 | 5.27% to 9.95% | 5.73% to 9.98% | -17.50% to -9.03% | -0.77% to 3.47% |
| 4 | 6.74% to 10.60% | 6.57% to 10.59% | -11.98% to -6.64% | -1.01% to 2.69% |
| 8 | 7.98% to 11.12% | 8.40% to 11.12% | -5.24% to -0.47% | 0.72% to 3.98% |
| 16 | 10.02% to 12.58% | 9.99% to 12.85% | 2.71% to 4.66% | -1.26% to 2.79% |
| 32 | 12.69% to 14.21% | 12.70% to 14.07% | 10.12% to 12.55% | -0.18% to 2.99% |
| 64 | 14.65% to 16.16% | 14.55% to 16.13% | 15.13% to 18.14% | 0.00% to 2.21% |

A development run with concurrent test work took 1.90% longer than pinned PHP for the complete four-service unshared build in one file with preload off. The final build saved 6.83% in that fixture and 8.49% in a repeat. Across all eight configurations, the repeated full build saved 7.86% to 10.00% with four services and saved 14.72% to 16.45% with 64. The isolated dump took 3.81% to 12.04% longer with four services and saved 15.89% to 18.73% with 64.

The first dump still takes longer for two, four and eight services. It saved time in every measured layout from 16 services upwards in this series. These results are specific to the fixtures. The small-container performance gate remains open.

## Service includes

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) uses a [Rust writer](src/dependency_injection/service_includes.rs) for the `include_once` lines of services and proxy classes, and for the closure that loads files shared by hot services. PHP still resolves classes, tracks resources, visits parents and interfaces, and calls explicit file getters in order. This lets one getter change a later definition. The bridge sees only the exported file expressions.

The service and proxy loops compare keys, including keys whose values are null. The shared loader uses `isset()` so it includes files with null flags. A referenced null can affect another key and stays in PHP. Each PHP loop binds its own `array_flip()` and `array_diff_key()` calls before using Rust. Custom namespace functions keep their original behavior.

The [Zend bridge](src/zend_bridge.c) reads live slots in insertion order even after PHP removes and reinserts a child. It applies PHP's numeric key rules. An inline proxy returns only its new file keys so generating many proxies avoids copying an ever larger array. The shared loader publishes its updated array once. The first occurrence of a file determines its position. An unsupported value or a block larger than 1 MiB gives control back to PHP before any of the tentative writes become visible.

The proxy-only closure is constant. For one new file the writer supplies the prefix and suffix to Zend and concatenates directly into the final string. When two classes share a source file, the writer compares the paths before allocating a set. The first prototype used the full batch for this pair. Over 15 rounds the method took 0.3% longer than pinned PHP without preload and saved 1.5% with preload. The revised measurements are below.

### Checking service includes

The [additional tests](tests/ServiceIncludesTest.php) exercise repeated dumps, the shared loader, a parent and child in one file, explicit file getters and a disabled inline loader. The [integration check](integration/di-service-includes.php) requires the extension to return complete output with matching file keys. A separate build that emitted `include` in the shared loader failed that check and the unmodified `PhpDumperTest::testHotPathOptimizations` both with and without preload.

An additional 10,240 cases per configuration compared the generated bytes and final file keys against the PHP loops. The helper handled all of them directly on release and debug PHP with OPcache and with preload plus tracing JIT. The cases included holes, duplicate expressions, numeric keys, embedded NULs and non-UTF-8 data. Six cases with disabled or redefined global functions delegated to PHP on each build. Early and late function overrides also matched PHP when calling the service method directly through reflection and as a closure, across five OPcache configurations.

### Measuring service includes

The [benchmark](benchmarks/di-service-includes.php) compares the file writer with the corresponding PHP loops on identical precomputed expressions. It also measures whole dumps with public services sharing a source file. Every fourth service is hot. The table gives median elapsed nanoseconds on macOS arm64 with PHP 8.5.6 and OPcache. Whole dumps use the pinned revision `42c5c3beed` and the current extension, including earlier changes.

```sh
python3 rust/tools/benchmark-json-controller.py --container-service-includes --rounds 31 --iterations 4096 --extension "$SYMFONY_RUST_TEST_EXTENSION" --report-only
```

| Case | PHP | Native | Time saved |
| --- | ---: | ---: | ---: |
| service 0 | 94.53 | 81.69 | 13.59% |
| inline_proxy 0 | 95.80 | 78.97 | 17.57% |
| hot_proxy 0 | 90.91 | 84.63 | 6.92% |
| service 1 | 163.99 | 95.86 | 41.55% |
| inline_proxy 1 | 186.45 | 118.78 | 36.29% |
| hot_proxy 1 | 165.41 | 115.24 | 30.33% |
| service 4 | 323.61 | 226.28 | 30.08% |
| inline_proxy 4 | 385.25 | 292.64 | 24.04% |
| hot_proxy 4 | 312.99 | 250.08 | 20.10% |
| service 64 | 3126.95 | 1911.45 | 38.87% |
| inline_proxy 64 | 3544.27 | 2182.30 | 38.43% |
| hot_proxy 64 | 2977.88 | 1795.56 | 39.70% |
| service 256 | 11746.09 | 6914.06 | 41.14% |
| inline_proxy 256 | 13385.41 | 8062.50 | 39.77% |
| hot_proxy 256 | 11837.25 | 6908.84 | 41.63% |
| dump single 4 | 54084.64 | 45019.70 | 16.76% |
| dump split 4 | 74459.31 | 61037.60 | 18.03% |
| dump single 64 | 657612.00 | 525937.50 | 20.02% |
| dump split 64 | 737106.81 | 590520.81 | 19.89% |
| dump single 256 | 2585552.00 | 2069885.50 | 19.94% |
| dump split 256 | 2879114.50 | 2306791.75 | 19.88% |

In the earlier run with 21 rounds of 2,048 iterations the writer saved 6.30% to 41.70%. Full dumps ranged from 11.68% slower to 25.94% faster. The single-file dump with 256 services took 11.68% longer in that run, which overlapped the builds. With those builds finished, the same 21-round command passed every case and saved 19.68% in that workload. The 31-round measurement above saved 19.94% in the same case. A separate CPU comparison rotated pinned PHP, the preceding extension (`d1eeb60e41`) and the current build over 15 rounds, with and without preload. All 21 output digests matched. Compared with the previous revision, which used the PHP loops, the writer saved 6.90% to 41.89% of CPU time. Repeated dumps ranged from 5.90% slower to 14.21% faster.

The following medians cover the actual `addServiceInclude()` method over 15 rounds of 4,096 invocations per case. CPU times in nanoseconds include reflection, file lookup and explicit file handling. The cases use an empty definition, an internal class, a user class, its already included file and a child sharing its parent's file. Resource tracking was off for these isolated calls. The complete build measurements below use the default tracking behavior.

| Preload | Case | PHP | Previous | Native | Saved vs PHP | Saved vs previous |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| Off | empty | 583.7 | 540.0 | 533.2 | 8.66% | 1.27% |
| Off | internal | 1104.2 | 1023.9 | 1016.1 | 7.98% | 0.76% |
| Off | one | 1968.0 | 1892.1 | 1839.6 | 6.53% | 2.77% |
| Off | loaded | 1900.4 | 1819.1 | 1820.8 | 4.19% | -0.09% |
| Off | parent | 3148.7 | 3068.6 | 3006.3 | 4.52% | 2.03% |
| On | empty | 586.7 | 537.8 | 531.2 | 9.45% | 1.23% |
| On | internal | 1102.8 | 1023.4 | 1014.6 | 7.99% | 0.86% |
| On | one | 1971.9 | 1888.7 | 1831.5 | 7.12% | 3.02% |
| On | loaded | 1900.4 | 1825.2 | 1810.5 | 4.73% | 0.80% |
| On | parent | 3139.2 | 3070.3 | 3014.9 | 3.96% | 1.81% |

### First dump with service includes

Three PHP-FPM workers alternated fresh requests for the same revisions. Each request built, compiled and dumped a new container. Public services mix constructors and factories. The unshared case pairs public pages with private line items. Output hashes matched across revisions and both extension versions tracked identical resources.

The first three times are median microseconds over 96 measured requests per case and worker. Percentages use pinned PHP as the reference. CPU covers the whole build. The final column isolates dumping and negative savings denote extra time.

| Services | Preload | Count | Layout | PHP | Previous | Native | Time saved | CPU saved | Dump time saved |
| --- | --- | ---: | --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Public | Off | 4 | single | 1362.1 | 1227.9 | 1242.1 | 8.81% | 9.05% | -12.27% |
| Public | Off | 4 | split | 1399.6 | 1291.7 | 1287.6 | 8.00% | 8.10% | -8.83% |
| Public | Off | 64 | single | 3619.3 | 3094.9 | 3079.2 | 14.92% | 14.64% | 16.04% |
| Public | Off | 64 | split | 3772.7 | 3221.2 | 3190.5 | 15.43% | 15.36% | 16.42% |
| Public | On | 4 | single | 1360.7 | 1249.9 | 1244.4 | 8.55% | 8.49% | -10.34% |
| Public | On | 4 | split | 1453.5 | 1326.8 | 1332.6 | 8.32% | 7.91% | -7.11% |
| Public | On | 64 | single | 3600.6 | 3059.2 | 3059.9 | 15.02% | 14.95% | 16.95% |
| Public | On | 64 | split | 3691.4 | 3126.7 | 3169.5 | 14.14% | 14.06% | 16.70% |
| Unshared | Off | 4 | single | 1450.8 | 1314.7 | 1323.1 | 8.80% | 8.84% | -15.89% |
| Unshared | Off | 4 | split | 1440.2 | 1326.8 | 1325.8 | 7.94% | 8.00% | -9.31% |
| Unshared | Off | 64 | single | 4348.0 | 3627.6 | 3627.1 | 16.58% | 16.64% | 16.12% |
| Unshared | Off | 64 | split | 4732.7 | 3888.8 | 3904.6 | 17.50% | 17.08% | 16.25% |
| Unshared | On | 4 | single | 1380.6 | 1269.8 | 1259.4 | 8.78% | 8.69% | -9.93% |
| Unshared | On | 4 | split | 1482.3 | 1379.8 | 1348.1 | 9.06% | 8.96% | -6.83% |
| Unshared | On | 64 | single | 4432.7 | 3697.3 | 3708.2 | 16.34% | 16.15% | 16.51% |
| Unshared | On | 64 | split | 4537.1 | 3814.4 | 3776.6 | 16.76% | 16.63% | 16.85% |

The full build saved 7.94% to 9.06% with four services and saved 14.14% to 17.50% with 64. The first dump alone took 6.83% to 15.89% longer with four services and saved 16.04% to 16.95% with 64. Relative to the preceding extension the first four-service dump ranged from 2.95% slower to 1.64% faster. The performance gate for small containers remains open.

We repeated the PHP-FPM comparison at four more sizes, with 96 observations per implementation for each combination of service kind, preload and layout. Each range shows the lowest and highest reduction in median elapsed time relative to the original PHP implementation. Negative values indicate additional time.

| Services | Full build | First dump only |
| ---: | ---: | ---: |
| 2 | 6.39% to 9.16% | -20.81% to -10.63% |
| 8 | 8.61% to 10.80% | -6.71% to -2.26% |
| 16 | 9.78% to 11.97% | 1.63% to 5.57% |
| 32 | 12.73% to 14.65% | 10.03% to 12.64% |

Among the sizes sampled, 16 services was the first size at which every first dump saved time. This result describes these fixtures only.

## Preload classes

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) now asks [Rust](src/dependency_injection/preload_classes.rs) for the classes to preload for each ordinary definition. The order matters. A service contributes its tags first, then its class, then its factory. A factory that is itself a definition continues the chain. A reference to another service ends it. Only a raw factory string is checked for an expression prefix and split at the first `::`.

Rust keeps duplicate entries and trims only leading and trailing backslashes. A service class equal to `"0"` is false in PHP. That same value in a tag or a callable array is a valid entry. Each name borrows its input bytes. Up to four names fit in the collector without a temporary heap allocation. The [bridge](src/zend_bridge.c) retains unchanged Zend strings and copies ranges only after validating the whole chain.

The first call to each unqualified PHP function runs in the original method, including the three independent calls to `trim()`. A custom getter, lazy definition, missing class attribute or unsupported data shape returns control to PHP before any callback runs. PHP also handles chains beyond 256 definitions and lists above 4,096 names. Those limits apply only to the native collector. Autoloading and reflection of parent classes remain in PHP.

### Checking preload classes

The [boundary tests](tests/PreloadClassesTest.php) exercise binary strings, duplicate tags, getter side effects and the original exception message. The [integration check](integration/di-preload-classes.php) requires a direct native result and verifies that changes to a nested definition are visible on the next call. In an isolated extension build, dropping service classes broke that check and nine original DI tests, both with and without preload.

A separate comparison matched all 10,240 cases on release and debug PHP, with OPcache and with preload plus tracing JIT. Each configuration returned 7,168 lists directly. Tests with early and late overrides of four namespace functions matched pinned PHP under five OPcache configurations. A consumer of the private Cargo package produced 512 lists containing duplicate, empty, binary and qualified names. All matched pinned PHP and the extension on release and debug PHP.

### Measuring preload classes

The [benchmark](benchmarks/di-preload-classes.php) calls `getClasses()` through reflection and separately generates complete containers with tagged public services. The table gives median elapsed nanoseconds on macOS arm64 with PHP 8.5.6 and OPcache. The reference is `42c5c3beed`. The native column includes earlier changes on this branch.

```sh
python3 rust/tools/benchmark-json-controller.py --container-preload-classes --rounds 31 --iterations 4096 --extension "$SYMFONY_RUST_TEST_EXTENSION" --report-only
```

| Case | PHP | Native | Time saved |
| --- | ---: | ---: | ---: |
| empty | 145.59 | 104.50 | 28.22% |
| class | 177.48 | 117.02 | 34.06% |
| factory | 197.37 | 128.84 | 34.72% |
| reference | 187.78 | 126.66 | 32.55% |
| string | 306.37 | 141.89 | 53.69% |
| tags | 274.70 | 193.86 | 29.43% |
| nested | 383.58 | 242.18 | 36.86% |
| dump single 4 | 45829.59 | 34948.41 | 23.74% |
| dump split 4 | 62276.53 | 50937.66 | 18.21% |
| dump single 64 | 574895.88 | 425278.62 | 26.03% |
| dump split 64 | 657237.00 | 492304.69 | 25.09% |
| dump single 256 | 2282708.25 | 1671010.25 | 26.80% |
| dump split 256 | 2575177.00 | 1927479.00 | 25.15% |

In the first 21 rounds with 2,048 iterations, list collection saved 27.45% to 53.83% and complete dumps saved 20.84% to 33.45%. A separate comparison rotated pinned PHP, the preceding extension (`23e0cf7dcc`) and the current build over 15 rounds with and without preload. Output hashes matched in all 13 cases. Relative to the preceding extension, list collection saved 27.86% to 54.13% of CPU time and full repeated dumps saved 0.91% to 5.62%.

### First dump with preload class collection

Three PHP-FPM workers alternated requests for the same revisions. Each request registered and compiled a fresh container and generated its cache. The public workload mixes ordinary services and factories. The unshared workload uses public pages with private line items. Generated output matched across revisions, and resource lists matched between the two extension builds.

The first three times are median microseconds for the full build over 96 measured requests per worker and case. Percentages compare the new build with pinned PHP. The last column shows just the time spent dumping the container. Negative savings mean the operation took longer.

| Services | Preload | Count | Layout | PHP | Previous | Native | Time saved | CPU saved | Dump time saved |
| --- | --- | ---: | --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Public | Off | 4 | single | 1610.2 | 1424.8 | 1401.2 | 12.98% | 12.61% | -8.13% |
| Public | Off | 4 | split | 1561.8 | 1371.8 | 1394.1 | 10.74% | 11.32% | -9.80% |
| Public | Off | 64 | single | 4547.9 | 3692.6 | 3766.2 | 17.19% | 16.05% | 17.32% |
| Public | Off | 64 | split | 3925.9 | 3274.5 | 3290.5 | 16.18% | 15.32% | 16.16% |
| Public | On | 4 | single | 1405.0 | 1252.8 | 1267.6 | 9.78% | 9.13% | -11.16% |
| Public | On | 4 | split | 1380.0 | 1271.0 | 1277.7 | 7.41% | 7.49% | -10.11% |
| Public | On | 64 | single | 3590.6 | 3121.6 | 3076.4 | 14.32% | 14.25% | 17.12% |
| Public | On | 64 | split | 3815.4 | 3287.2 | 3210.3 | 15.86% | 15.63% | 16.61% |
| Unshared | Off | 4 | single | 1496.4 | 1350.1 | 1343.1 | 10.24% | 9.60% | -13.58% |
| Unshared | Off | 4 | split | 1656.9 | 1564.2 | 1497.6 | 9.61% | 10.28% | -6.89% |
| Unshared | Off | 64 | single | 4483.9 | 3836.4 | 3760.1 | 16.14% | 15.91% | 16.22% |
| Unshared | Off | 64 | split | 4603.1 | 3916.1 | 3868.6 | 15.96% | 16.01% | 14.19% |
| Unshared | On | 4 | single | 1405.8 | 1284.8 | 1267.0 | 9.87% | 9.58% | -9.09% |
| Unshared | On | 4 | split | 1429.3 | 1298.1 | 1303.1 | 8.83% | 8.58% | -7.27% |
| Unshared | On | 64 | single | 4298.5 | 3618.7 | 3604.8 | 16.14% | 16.17% | 17.75% |
| Unshared | On | 64 | split | 4473.3 | 3766.3 | 3716.0 | 16.93% | 16.87% | 17.50% |

The full build saved 7.41% to 12.98% with four services and saved 14.32% to 17.19% with 64. The isolated first dump took 6.89% to 13.58% longer with four services and saved 14.19% to 17.75% with 64. Against the preceding extension, the first dump ranged from 3.71% slower to 2.67% faster for four services. This measurement does not establish a consistent first-request gain from this change. The small-container performance gate remains open.

## Constructor tables

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) now asks the [Rust writer](src/dependency_injection/factory_tables.rs) for the synthetic ID, method and file tables together. It scans sorted definitions once. Synthetic IDs retain their order and exclude the container itself. Public services in the class claim method names first. Deprecated aliases follow in alias insertion order. Separate files claim names last, even when their service IDs sort first. A deprecated hot service belongs in the file table.

The [bridge](src/zend_bridge.c) follows the read-only reference left by PHP’s `ksort()`. The [name allocator](src/dependency_injection.rs) shares two private copies across the batch and separates them only on the first write. A table that already has all its names returns just the generated bytes. PHP binds the original export and method-name call sites before publishing any new reservations. Ordinary aliases still go through the existing sorted alias generator.

Custom builders, definitions and aliases, lazy objects, numeric table keys and unsupported exports can invalidate the whole batch. PHP then runs the individual map generators in their original order. A user callback can still change a later service or throw after earlier names have been reserved.

### Checking constructor tables

The [additional tests](tests/FactoryTablesTest.php) check collisions across tables, changes made by a custom alias and reservations visible after a definition throws. The [direct integration check](integration/di-factory-tables.php) requires the extension to supply complete tables and checks that provisional names never leak. A deliberately wrong method table property in a separate native build caused 43 errors and 59 failures in the original suite with and without preload. Both correct builds matched the original 2,247 results, including 4,974 assertions and 10 unchanged skips.

In a local comparison, pinned PHP, the PHP fallback and native execution produced identical class prefixes and name reservations on 10,240 inputs per configuration. The native helper returned tables directly for 7,900 of them. This covered release and debug PHP with normal OPcache and with preload plus tracing JIT. Eight namespaced functions were also replaced at three points in a sequence of 384 calls. The output, exceptions, call counts and both method name tables agreed under five OPcache configurations on both PHP builds.

### Measuring constructor tables

The [benchmark](benchmarks/di-factory-tables.php) includes a synthetic context, a deprecated alias that competes for the first service name and a mix of hot and ordinary services. Build resets the two name tables before invoking `startClass()`. Repeat keeps the names. Both cases include reflection and the rest of the class prefix. Dump generates the entire container on a new dumper. Each case checks the source and the reservation order.

```sh
python3 rust/tools/benchmark-json-controller.py --container-factory-tables --rounds 31 --iterations 4096 --extension "$SYMFONY_RUST_TEST_EXTENSION" --report-only
```

These are median elapsed nanoseconds on macOS arm64 with PHP 8.5.6 and OPcache. The PHP column uses revision `42c5c3beed`. The native column includes earlier work on this branch.

| Work | Layout | Services | PHP | Native | Time saved |
| --- | --- | ---: | ---: | ---: | ---: |
| build | single | 1 | 4227 | 3260 | 22.88% |
| repeat | single | 1 | 3362 | 2792 | 16.95% |
| dump | single | 1 | 22948 | 18752 | 18.28% |
| build | split | 1 | 4553 | 3518 | 22.73% |
| repeat | split | 1 | 3693 | 3064 | 17.01% |
| dump | split | 1 | 36514 | 32762 | 10.27% |
| build | single | 4 | 6734 | 3946 | 41.40% |
| repeat | single | 4 | 4877 | 3138 | 35.65% |
| dump | single | 4 | 46128 | 35821 | 22.34% |
| build | split | 4 | 7579 | 4238 | 44.08% |
| repeat | split | 4 | 5630 | 3396 | 39.68% |
| dump | split | 4 | 64587 | 51646 | 20.04% |
| build | single | 64 | 55444 | 17155 | 69.06% |
| repeat | single | 64 | 34043 | 8376 | 75.39% |
| dump | single | 64 | 502875 | 366232 | 27.17% |
| build | split | 64 | 62959 | 18456 | 70.69% |
| repeat | split | 64 | 40816 | 9725 | 76.17% |
| dump | split | 64 | 578766 | 424076 | 26.73% |
| build | single | 256 | 209948 | 57115 | 72.80% |
| repeat | single | 256 | 127708 | 25669 | 79.90% |
| dump | single | 256 | 1979834 | 1434823 | 27.53% |
| build | split | 256 | 238521 | 61552 | 74.19% |
| repeat | split | 256 | 155206 | 30982 | 80.04% |
| dump | split | 256 | 2242104 | 1643490 | 26.70% |

An earlier run with 21 rounds and 2,048 iterations saved 22.62% to 73.98% for build, saved 17.18% to 80.04% for repeat and saved 10.39% to 28.10% for dump. A separate 15-round comparison rotated pinned PHP, the previous extension at `ae843797e0` and the current extension, both with and without preloading. All eight serialized results matched by digest. Compared with the previous extension, process CPU time saved 2.92% to 21.13% for build and saved 7.58% to 19.88% for repeat. Full dump CPU time ranged from 2.18% slower to 4.31% faster. The two slower results were 256-service dumps without preload, with only three dumps per sample. A 21-round repeat using 24 dumps per sample saved 0.38% to 1.06% across both layouts and preload settings at that size.

### First dump with constructor tables

Three PHP-FPM workers alternated request order across the same revisions. The public workload registers a mix of constructors and factories. The unshared workload pairs public pages with private line items. Every request builds a new container and generates the cache once. The generated content matched by digest across all three workers. Resource tracking also matched between native revisions. The first sample per case warmed the worker and the next 96 provided the medians.

The first three times are elapsed microseconds for the complete build. Percentages compare the current extension with pinned PHP. Negative savings indicate extra time. CPU covers the whole request-side build. The last column isolates the dump.

| Services | Preload | Count | Layout | PHP | Previous | Native | Time saved | CPU saved | Dump time saved |
| --- | --- | ---: | --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Public | Off | 4 | single | 1434.8 | 1277.5 | 1277.3 | 10.98% | 10.30% | -9.32% |
| Public | Off | 4 | split | 1471.6 | 1304.5 | 1320.3 | 10.28% | 10.46% | -6.15% |
| Public | Off | 64 | single | 3897.0 | 3316.2 | 3302.4 | 15.26% | 15.37% | 16.21% |
| Public | Off | 64 | split | 3965.2 | 3412.4 | 3395.2 | 14.37% | 14.43% | 14.85% |
| Public | On | 4 | single | 1391.9 | 1271.4 | 1274.6 | 8.43% | 8.50% | -10.98% |
| Public | On | 4 | split | 1428.5 | 1299.8 | 1316.6 | 7.84% | 7.94% | -5.80% |
| Public | On | 64 | single | 3693.2 | 3129.7 | 3150.2 | 14.70% | 14.75% | 17.13% |
| Public | On | 64 | split | 3880.3 | 3267.0 | 3255.9 | 16.09% | 15.90% | 16.92% |
| Unshared | Off | 4 | single | 1509.2 | 1397.9 | 1381.4 | 8.47% | 8.43% | -8.82% |
| Unshared | Off | 4 | split | 1530.0 | 1391.3 | 1381.8 | 9.69% | 9.66% | -4.73% |
| Unshared | Off | 64 | single | 4637.5 | 3875.7 | 3904.6 | 15.80% | 15.40% | 14.12% |
| Unshared | Off | 64 | split | 4919.3 | 4094.9 | 4167.9 | 15.27% | 14.41% | 13.66% |
| Unshared | On | 4 | single | 1500.0 | 1364.6 | 1391.5 | 7.24% | 7.28% | -13.09% |
| Unshared | On | 4 | split | 1499.8 | 1374.6 | 1339.2 | 10.70% | 10.17% | -6.93% |
| Unshared | On | 64 | single | 4541.8 | 3825.1 | 3815.5 | 15.99% | 16.52% | 16.99% |
| Unshared | On | 64 | split | 4742.4 | 3967.6 | 3901.2 | 17.74% | 16.77% | 16.40% |

The full build saved 7.24% to 10.98% for four services and saved 14.37% to 17.74% for 64. The first dump alone took 4.73% to 13.09% longer at four services and saved 13.66% to 17.13% at 64. Against the preceding extension, total time ranged from 1.97% slower to 2.57% faster at four services and ranged from 1.78% slower to 1.67% faster at 64.

In a separate instrumented run on four public services, the interval from the first table through the end of the class prefix fell from 18.0 to 17.73 microseconds in one file and from 19.04 to 18.46 microseconds in split files. Pinned PHP took 13.88 and 14.58 microseconds respectively. The small-container performance requirement remains open.

## Service headers

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) can now generate the beginning of a class-backed service method in [Rust](src/dependency_injection/service_headers.rs). It uses the existing method reservation, including any suffix required by an earlier collision. The writer escapes comment terminators in binary IDs and class names, handles parameter annotations, and adds the lazy argument for lazy services and separate files. A hot tag keeps the method in the container. The generated body continues through the same PHP code.

The first call to each group of namespaced functions runs in PHP. A separate file can be the first use of its signature replacement. Long classes and return annotations can be the first use of the environment lookup. The [bridge](src/zend_bridge.c) reads declared fields only on ordinary Symfony objects. New reservations, custom definitions, deprecations, factory-only definitions and possible environment substitutions stay with PHP. The same applies to oversized inputs and ambiguous replacements inside comments.

### Checking service headers

The [unit tests](tests/ServiceHeadersTest.php) cover collisions, changing visibility, binary names, hot tags, inline factories and application overrides. The [integration check](integration/di-service-headers.php) exercises 256 combinations and compares the complete prefix with independently constructed bytes. Replacing `Gets` with `Got` in a separate native build failed the integration check and 61 original tests in both preload modes. The correct build matched all 2,247 DependencyInjection results including 10 existing skips.

An additional local comparison used 10,240 inputs per configuration. It compared pinned PHP, the branch without the extension and native execution on release and debug PHP, with and without preload. All results matched, including 7,186 direct native responses per configuration. Five namespace overrides installed before or during generation produced the same calls and exceptions in five OPcache configurations. Separate runs with five disabled functions replaced in PHP also matched.

### Measuring service headers

The [benchmark](benchmarks/di-service-headers.php) compares PHP revision `42c5c3beed` and the branch on macOS arm64 with PHP 8.5.6 and OPcache. The first six rows time complete calls to `addService()` with a reserved name and a fixed error body. They include reflection, the service reset and the generated throw. The numeric rows time entire repeated dumps of compiled containers with that many public services. One service out of four carries a hot tag. All figures are median elapsed nanoseconds.

```sh
python3 rust/tools/benchmark-json-controller.py --container-service-headers --rounds 31 --iterations 4096 --extension "$SYMFONY_RUST_TEST_EXTENSION" --report-only
```

| Layout | Input or services | PHP | Native | Time saved |
| --- | --- | ---: | ---: | ---: |
| single | class | 1143 | 738 | 35.50% |
| single | parameter | 1228 | 750 | 38.91% |
| single | long | 1258 | 774 | 38.47% |
| split | class | 1322 | 814 | 38.40% |
| split | parameter | 1435 | 822 | 42.74% |
| split | long | 1448 | 868 | 40.03% |
| single | 1 | 19900 | 16383 | 17.67% |
| split | 1 | 34613 | 30809 | 10.99% |
| single | 4 | 50201 | 38873 | 22.56% |
| split | 4 | 68918 | 58002 | 15.84% |
| single | 64 | 629406 | 481932 | 23.43% |
| split | 64 | 715469 | 548383 | 23.35% |
| single | 256 | 2524166 | 1901531 | 24.67% |
| split | 256 | 2784229 | 2188958 | 21.38% |

An earlier run with 21 rounds and 2,048 iterations saved 33.05% to 42.86% for individual methods and saved 9.96% to 24.92% for repeated dumps. Both comparisons include earlier native work on the branch.

### First dump with service headers

Three PHP-FPM workers rotated request order across pinned PHP, the previous extension at `e29367147f` and this version. Each worker discarded the first sample per case. Each of the next 96 requests registered services, compiled a new builder and dumped it once. The public case used a mix of constructors and factories. The unshared case paired public pages with private line items. All runtimes produced the same serialized output bytes by digest. The two native revisions also agreed on tracked resources.

The first three times below are median elapsed microseconds for the complete build. The percentages compare the current revision to pinned PHP. Negative savings indicate extra time. The CPU column covers the whole build. The last column isolates the dump.

| Services | Preload | Count | Layout | PHP | Previous | Native | Time saved | CPU saved | Dump time saved |
| --- | --- | ---: | --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Public | Off | 4 | single | 1342.6 | 1262.9 | 1227.4 | 8.58% | 9.09% | -11.77% |
| Public | Off | 4 | split | 1359.1 | 1213.5 | 1229.4 | 9.54% | 9.42% | -10.12% |
| Public | Off | 64 | single | 3552.7 | 3077.7 | 3053.4 | 14.05% | 13.94% | 15.72% |
| Public | Off | 64 | split | 3666.1 | 3192.9 | 3106.3 | 15.27% | 15.05% | 15.63% |
| Public | On | 4 | single | 1305.6 | 1185.5 | 1196.8 | 8.33% | 8.56% | -11.42% |
| Public | On | 4 | split | 1332.2 | 1215.2 | 1224.6 | 8.08% | 8.06% | -5.82% |
| Public | On | 64 | single | 3568.2 | 3037.9 | 3037.4 | 14.88% | 14.55% | 17.29% |
| Public | On | 64 | split | 3647.0 | 3144.0 | 3118.2 | 14.50% | 14.45% | 15.81% |
| Unshared | Off | 4 | single | 1405.1 | 1268.4 | 1281.2 | 8.81% | 8.07% | -15.96% |
| Unshared | Off | 4 | split | 1493.4 | 1382.0 | 1342.3 | 10.12% | 10.24% | -6.58% |
| Unshared | Off | 64 | single | 4592.0 | 3898.6 | 3844.0 | 16.29% | 16.16% | 14.23% |
| Unshared | Off | 64 | split | 4540.6 | 3846.0 | 3857.7 | 15.04% | 15.10% | 13.79% |
| Unshared | On | 4 | single | 1431.4 | 1313.2 | 1279.2 | 10.63% | 10.29% | -10.17% |
| Unshared | On | 4 | split | 1491.1 | 1392.0 | 1354.4 | 9.17% | 8.09% | -6.19% |
| Unshared | On | 64 | single | 4363.5 | 3703.6 | 3695.9 | 15.30% | 15.26% | 14.96% |
| Unshared | On | 64 | split | 4586.9 | 3938.1 | 3880.4 | 15.40% | 15.38% | 15.26% |

For four services, the full build saved 8.08% to 10.63% against PHP. The dump alone took 5.82% to 15.96% longer. Compared with the preceding extension, total time ranged from 1.31% slower to 2.87% faster. At 64 services, the dump saved 13.79% to 17.29% against PHP and ranged from 0.01% slower to 6.42% faster against the preceding extension.

A separate experiment moved the first function checks into a second native entry point. It reduced first-dump time in five of eight small cases and increased it in three. The single entry point remains. Profiling also showed startup costs in the method maps, include generation and instance creation. The small-container performance requirement remains open.

## Lazy proxy factories

[LazyServiceDumper](../src/Symfony/Component/DependencyInjection/LazyProxy/PhpDumper/LazyServiceDumper.php) now asks the [Rust writer](src/dependency_injection/proxy_factories.rs) for the initialization block. Ghosts receive the existing object. Direct proxies invoke a factory. A generated wrapper or a differently spelled class alias uses the container's proxy creator. Shared factories publish the result in the current public or private slot. Unshared factories return the new instance without publishing it.

The [Zend bridge](src/zend_bridge.c) only looks up linked classes without autoloading. It checks the exact definition and reads the current visibility, sharing flag, tags, canonical class and parent chain. PHP handles subclasses, lazy definitions, unresolved classes, runtime observers, serialization callbacks and unsupported inputs. The [adapter](src/dependency_injection.rs) lets PHP bind the original namespace functions before reusing a path. The first check validates the tag shape without constructing or hashing the name. No class, tag or object is cached between calls.

For plain interface tags, the input to PHP's bundled xxHash routine contains the dumper salt, the canonical class and the serialized interface list in insertion order. The generated name starts with the declared short class name. Its suffix uses the last seven hexadecimal digits with the first letter capitalized when it is alphabetic. Without the bundled header or with nonstandard PCRE settings the extension leaves these generated names to PHP. The 4,096-byte input bounds on names, salt and service IDs, the 64-interface bound and the 1 MiB output bound also return control to PHP. Selection of lazy candidates, application proxy dumpers and the wrapper class bodies remain in PHP.

### Checking lazy factories

The [unit tests](tests/ProxyFactoriesTest.php) cover visibility changes, binary IDs, aliases, salts, tag order, autoload exceptions and mutations during serialization. The [integration check](integration/di-proxy-factories.php) checks binding masks and follows 512 changes to visibility, sharing and the initialization expression. In a separate build, emitting a proxy in place of a ghost failed this check and broke six original tests in each preload mode.

The [controller check](integration/di-proxy-factories-controller.php) compares every generated file, moves both cache layouts and serves requests across all four PHP and native producer and consumer pairs. A shared lazy catalog records when the controller first reads its price. Each cycle checks both a shared and a fresh controller before the container resets.

An additional application used two interfaces in opposite tag orders, eight products and shared and unshared services. Release and debug PHP served 3,072 requests from relocated caches. Each run constructed exactly 208 products in 128 requests. The pinned, PHP fallback and native dumpers also agreed on 10,240 combinations per configuration, including 5,944 direct native results and cases deliberately delegated to PHP. The comparison ran on both PHP builds with ordinary OPcache and with preload plus tracing JIT. Eight namespaced functions were overridden before and during calls in five OPcache configurations, with matching output, invocation counts and exceptions.

### Measuring lazy factories

On macOS arm64 with PHP 8.5.6, the [benchmark](benchmarks/di-proxy-factories.php) uses the same definitions on the branch and on PHP revision `42c5c3beed`. It checks the loaded source paths, selected factory form, sharing and repeatability. Run from the repository root with a release extension.

```sh
python3 rust/tools/benchmark-json-controller.py --container-proxy-factories --rounds 31 --iterations 4096 --extension "$SYMFONY_RUST_TEST_EXTENSION"
```

Median elapsed nanoseconds per call to `getProxyFactoryCode()` follow. The initial version spent extra time on classes requiring a generated name. Generating the name in Rust removed that regression. Deferring the name calculation during binding saved 16.21% to 18.38% in user CPU time across three focused comparisons with the intermediate build. Once bound, those three cases ranged from 0.69% slower to 0.17% faster. Each comparison used 31 alternating pairs of processes with 8,192 calls per case.

| Definition | Shared PHP | Shared native | Time saved | Fresh PHP | Fresh native | Time saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| ghost | 405 | 170 | 57.95% | 254 | 151 | 40.69% |
| proxy | 529 | 195 | 63.06% | 377 | 179 | 52.69% |
| alias | 523 | 200 | 61.80% | 374 | 181 | 51.71% |
| case | 512 | 184 | 64.15% | 362 | 165 | 54.36% |
| interface | 757 | 269 | 64.45% | 601 | 247 | 58.83% |
| abstract | 756 | 272 | 64.01% | 602 | 252 | 58.11% |
| internal | 772 | 267 | 65.48% | 619 | 246 | 60.24% |
| tag | 774 | 290 | 62.51% | 618 | 271 | 56.15% |
| ancestor | 836 | 268 | 67.89% | 682 | 248 | 63.69% |
| object | 753 | 275 | 63.43% | 603 | 256 | 57.53% |

Complete CLI dumps reuse one compiled builder and create a new dumper for each iteration. Times are in microseconds. The initial run used 21 rounds at 2,048 iterations alongside other validation. One split service was slower. The repeat used the command above after the builds finished. Both measurements are retained.

| Layout | Services | PHP repeat | Native repeat | Repeat time saved | Initial time saved |
| --- | ---: | ---: | ---: | ---: | ---: |
| single | 1 | 24.27 | 21.37 | 11.92% | 15.70% |
| split | 1 | 37.86 | 35.56 | 6.09% | -21.41% |
| single | 4 | 65.60 | 56.72 | 13.54% | 17.50% |
| split | 4 | 88.63 | 77.24 | 12.84% | 20.45% |
| single | 64 | 813.86 | 689.49 | 15.28% | 15.49% |
| split | 64 | 896.08 | 771.67 | 13.88% | 14.21% |
| single | 256 | 3224.51 | 2734.31 | 15.20% | 14.89% |
| split | 256 | 3511.75 | 3023.55 | 13.90% | 14.51% |

Three persistent PHP-FPM workers rotated request order. Each request created a builder, registered the services, compiled the container and generated its first cache. The comparison checked the source classes, worker identity, generated bytes and the two extension builds' tracked resources. The 16 cases varied service count, interface tags, cache layout and preload. The first run used 96 measured requests per worker and case. The repeat used 144.

| Services | Stage | Initial vs PHP | Repeat vs PHP | Repeat vs extension at `226dc0dff6` |
| ---: | --- | --- | --- | --- |
| 4 | First dump | took 6.44% to 13.31% longer | took 4.62% to 9.33% longer | ranged from 2.95% slower to 2.01% faster |
| 4 | Full build | saved 1.87% to 12.36% | saved 7.53% to 9.41% | ranged from 1.27% slower to 1.94% faster |
| 64 | First dump | saved 7.27% to 10.21% | saved 9.12% to 10.08% | saved 0.43% to 2.78% |
| 64 | Full build | saved 11.43% to 16.02% | saved 12.40% to 13.38% | ranged from 0.11% slower to 0.97% faster |

Four-service first dumps still take longer than pinned PHP. The component performance gate remains open.

## Argument emission

A first call can discover that PHP still needs to bind a function in the dumper's namespace. In that case PHP renders the whole batch. The [argument writer](src/dependency_injection/constructor_arguments.rs) now stops storing output as soon as it finds a missing binding. It still counts the exact number of bytes and visits every remaining argument. An unsupported value still delegates the batch to PHP. A later argument can also add a missing function to the result.

The [extension](src/dependency_injection.rs) delays the Zend array until there is a string to return. Subsequent calls reuse a scratch buffer within the batch. The first allocation leaves room for a short method call. Integer formatting uses the locked `itoa` version and preserves PHP's subtraction expression for the smallest signed 64-bit integer. [Circular services](src/dependency_injection/circular_services.rs) write their escaped key into the same buffer. Neither the bindings nor any PHP object lives in the writer across calls.

### Argument checks

The [integration check](integration/di-argument-emission.php) exercises a missing function after a local variable, a second missing function, an unsupported tail and the byte immediately before, at and after the 1 MiB limit. Disabling the size check for unbound calls in a separate build failed this check. Both runs of the original component suite still passed with their usual ten skips. The [additional tests](tests/ArgumentEmissionTest.php) alternate inputs around the 4,096 value and identifier limits.

Release and debug PHP each matched `4fe7e4b5de` on 160,140 comparisons covering partial bindings, namespace overrides and size boundaries. Four integration scripts ran with OPcache disabled, enabled, preloaded, using tracing JIT and using both preload and JIT. The separate service generation comparison matched pinned PHP on 9,600 inputs across 24 JIT settings. Persistent PHP-FPM workers matched on 19,200 service blocks per preload mode.

### Argument measurements

The [direct benchmark](benchmarks/di-argument-emission.php) forces the binding state on each call. It reports user CPU nanoseconds per helper call. These figures exclude the PHP fallback and describe the two native paths separately. On macOS arm64 with PHP 8.5.6 and CLI OPcache, 41 alternating process pairs ran 8,192 calls per case. The table compares medians against the extension at `4fe7e4b5de`.

```sh
php -n -d opcache.enable_cli=1 -d "extension=$SYMFONY_RUST_TEST_EXTENSION" rust/benchmarks/di-argument-emission.php 8192
```

| Input | Unbound before | Unbound now | CPU saved | Bound before | Bound now | CPU saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| One integer | 132.2 | 77.3 | 41.55% | 109.0 | 104.2 | 4.37% |
| Six integers | 382.2 | 112.3 | 70.62% | 357.5 | 238.4 | 33.32% |
| 64 integers | 1981.1 | 480.0 | 75.77% | 1963.7 | 1556.0 | 20.76% |
| Nested values | 596.8 | 360.0 | 39.68% | 452.4 | 364.9 | 19.35% |
| One method | 249.0 | 152.6 | 38.73% | 179.2 | 133.9 | 25.27% |
| Three methods | 813.7 | 473.3 | 41.84% | 654.3 | 583.9 | 10.76% |
| Circular service | 393.9 | 238.4 | 39.48% | 294.2 | 205.6 | 30.12% |

The following CLI benchmarks compare the complete branch with PHP at `42c5c3beed`. Each used 21 rounds and an iteration setting of 1,024. The ranges give the reduction in median elapsed time across cases. Full dumps reuse the compiled builder within one process.

| Benchmark | Individual cases | Time saved | Full dumps | Time saved |
| --- | ---: | ---: | ---: | ---: |
| [`constructor-arguments`](benchmarks/di-constructor-arguments.php) | 13 | 20.80% to 79.42% | 12 | 8.66% to 19.58% |
| [`service-setup`](benchmarks/di-service-setup.php) | 12 | 47.78% to 83.67% | 12 | 8.63% to 19.98% |
| [`circular-services`](benchmarks/di-circular-services.php) | 12 | 21.67% to 80.18% | 12 | 8.12% to 28.58% |
| [`unshared-factories`](benchmarks/di-unshared-factories.php) | 12 | 19.60% to 49.24% | 12 | 8.71% to 23.15% |

For a fresh builder, three persistent PHP-FPM workers used pinned PHP, the previous extension and this build. Each of 16 combinations ran 96 measured requests per worker, rotating their order and checking the generated output. The timer covers construction, registration, compilation and the first dump. The inputs used public definitions or pairs of related services, single or split files and both preload modes.

| Services | Total vs pinned PHP | First dump alone vs pinned PHP | Total vs previous extension |
| ---: | --- | --- | --- |
| 4 | saved 7.06% to 11.62% | took 5.07% to 11.56% longer | ranged from 1.00% slower to 4.61% faster |
| 64 | saved 14.12% to 18.15% | saved 11.93% to 14.57% | ranged from 0.91% slower to 2.56% faster |

The first dump of four services remains slower than pinned PHP. The full build measurements also vary in both directions against the previous extension. The direct helper gains do not establish a uniform application speedup.

## Listing service tags

[ContainerBuilder::findTags()](../src/Symfony/Component/DependencyInjection/ContainerBuilder.php) returns the first occurrence of each key in definition order. If two definitions carry `[a, b]` and `[a, c]`, the result has keys 0, 1 and 3. Multiple sets of attributes under one name count once within that definition. PHP keeps integer keys as integers, including negative keys. [UnusedTagsPass](../src/Symfony/Bundle/FrameworkBundle/DependencyInjection/Compiler/UnusedTagsPass.php) uses both this list and `findUnusedTags()`.

The [Rust traversal](src/dependency_injection/tagged_services.rs) reads the current tag maps and checks each name against one temporary Zend table. For unused tags, Rust seeds the table with names already queried through `findTaggedServiceIds()` or `findTaggedResourceIds()`. This removes duplicates and queried tags in one pass. A query for `"1"` removes the integer key `1` and leaves `"01"` untouched. The [position counter](src/dependency_injection/service_ids.rs) shared with [service ID enumeration](#listing-service-ids) keeps gaps for the complete list and closes them for unused tags.

The [bridge](src/zend_bridge.c) checks only the private tag property on ordinary definitions. Zend owns the result and the temporary table. The reader copies keys without retaining attribute objects. On encountering a lazy definition, a custom getter or an unsupported value, it releases the temporary result before PHP resumes the original traversal. Overrides can change later definitions or record new queries. In those cases PHP reads the queries after calling `findTags()`.

The methods bind their namespace functions independently. A first call with no definitions leaves `array_keys` unresolved. An initial `findTags()` does not select the functions used for filtering. A direct call to the helper cannot bind the PHP methods. The request holds only the binding flags and validated class information between calls.

### Service tag checks

[Eight tests](tests/ServiceTagNamesTest.php) cover index gaps, append positions, numeric and binary names, queries that throw, live changes, overrides, lazy definitions and weak references. The [integration probe](integration/di-service-tag-names.php) checks both native results and the fallback when PHP functions are declared early or late, the first loop is empty, or `array_diff` is disabled. Reversing the duplicate decision in a separate build failed the original `testFindTags` and `testFindUnusedTags` plus six new tests in both preload modes.

All 16 reports on macOS arm64 with PHP 8.5.6 and debug PHP 8.5.14 matched across 2,247 DependencyInjection cases with 4,974 assertions and 10 existing skips. The reference, PHP adapter and extension produced identical results on 1,024 generated containers, 20 tag traces and four namespace scenarios. Six persistent PHP-FPM workers each served 12 requests with 128 containers per request. Three cache layouts produced identical PHP files and 480 matching controller responses per backend with tag lists checked before and after compilation.

### Service tag measurements

Run the [workload](benchmarks/di-service-tag-names.php) with CLI OPcache. Repeat with `--preload-compiler` for the preloaded comparison.

```sh
python3 rust/tools/benchmark-json-controller.py --container-service-tag-names --extension "$extension" --rounds 31 --iterations 16384
```

The table shows median microseconds per repeated call over 31 rounds on PHP 8.5.6. The size counts additional definitions. The empty case retains the built-in definition. Each comparison uses the PHP reference at `42c5c3beed`. The final column reports time saved in a separate comparison against the extension at `7a565e7003` without compiler preload.

| Method and case | PHP | Rust | PHP preloaded | Rust preloaded | Time saved vs prior extension |
| --- | ---: | ---: | ---: | ---: | ---: |
| findTags empty 0 | 0.14 | 0.07 | 0.13 | 0.06 | +50.45% |
| findUnusedTags empty 0 | 0.19 | 0.08 | 0.18 | 0.08 | +56.40% |
| findTags same 1 | 0.21 | 0.10 | 0.21 | 0.10 | +51.70% |
| findUnusedTags same 1 | 0.28 | 0.12 | 0.28 | 0.12 | +57.57% |
| findTags mixed 4 | 0.80 | 0.35 | 0.80 | 0.35 | +56.83% |
| findUnusedTags mixed 4 | 1.13 | 0.40 | 1.11 | 0.40 | +64.74% |
| findTags queried 64 | 5.22 | 1.24 | 5.19 | 1.21 | +76.40% |
| findUnusedTags queried 64 | 5.57 | 1.28 | 5.49 | 1.27 | +77.04% |
| findTags unique 256 | 22.44 | 6.06 | 22.12 | 6.01 | +72.77% |
| findUnusedTags unique 256 | 22.68 | 6.07 | 22.24 | 6.04 | +73.44% |
| findTags none 1024 | 48.32 | 2.71 | 48.31 | 2.71 | +94.44% |
| findUnusedTags none 1024 | 49.18 | 2.70 | 48.65 | 2.68 | +94.43% |
| findTags rare 1024 | 50.40 | 3.40 | 50.35 | 3.31 | +93.24% |
| findUnusedTags rare 1024 | 51.38 | 3.41 | 50.57 | 3.32 | +93.23% |
| findTags same 1024 | 73.28 | 12.99 | 73.44 | 12.80 | +82.65% |
| findUnusedTags same 1024 | 73.79 | 12.96 | 74.40 | 12.83 | +82.73% |
| findTags unique 1024 | 88.88 | 32.72 | 89.39 | 31.83 | +63.71% |
| findUnusedTags unique 1024 | 89.39 | 32.65 | 89.49 | 32.37 | +63.32% |
| findTags numeric 1024 | 95.97 | 20.74 | 96.25 | 20.51 | +78.99% |
| findUnusedTags numeric 1024 | 96.61 | 20.71 | 96.37 | 20.39 | +78.93% |
| findTags mixed 1024 | 163.52 | 79.08 | 161.40 | 78.02 | +51.78% |
| findUnusedTags mixed 1024 | 187.10 | 76.42 | 184.09 | 76.90 | +57.74% |
| findTags wide 1024 | 150.30 | 70.30 | 150.02 | 70.18 | +53.54% |
| findUnusedTags wide 1024 | 159.15 | 69.67 | 154.39 | 69.33 | +55.08% |
| findTags queried 1024 | 85.54 | 21.70 | 84.64 | 20.83 | +75.37% |
| findUnusedTags queried 1024 | 86.93 | 21.53 | 85.64 | 20.54 | +75.58% |
| findTags sparse 1024 | 61.19 | 24.00 | 61.12 | 23.75 | +60.42% |
| findUnusedTags sparse 1024 | 60.84 | 23.97 | 59.53 | 23.43 | +61.32% |

All 92 cases took less time than PHP. The reduction ranged from 43.88% to 94.52% without compiler preload and from 44.26% to 94.51% with it. Compared with the previous extension, time fell by 43.83% to 94.93% across all 92 cases. In separate checks, [52 service ID cases](#service-id-listing-measurements), [48 bulk definition cases](#bulk-definition-measurements) and [18 decorator stack cases](benchmarks/di-decorator-stacks.php) stayed faster than PHP.

Three PHP-FPM runs with compiler preload each used 121 requests per case after three warmups. The table reports medians over all 363 samples per case, rotating the worker order and the case order. Each request built a fresh container before timing the first call and the next 64 calls. Each added definition had a distinct tag and one common tag. The unused cases queried that common tag before timing.

| Case | First PHP (µs) | First Rust (µs) | Repeated PHP (µs) | Repeated Rust (µs) |
| --- | ---: | ---: | ---: | ---: |
| all 0 | 2.416 | 4.208 | 0.148 | 0.074 |
| unused 0 | 2.583 | 2.667 | 0.201 | 0.099 |
| all 1 | 3.000 | 3.958 | 0.288 | 0.134 |
| unused 1 | 2.959 | 2.375 | 0.381 | 0.148 |
| all 4 | 4.583 | 4.958 | 1.172 | 0.496 |
| unused 4 | 6.625 | 4.541 | 1.743 | 0.243 |
| all 64 | 10.458 | 7.417 | 6.510 | 1.911 |
| unused 64 | 12.500 | 5.375 | 8.054 | 1.795 |
| all 1024 | 117.416 | 49.708 | 120.730 | 40.023 |
| unused 1024 | 129.542 | 41.583 | 147.814 | 39.380 |

Machine load varied considerably between runs. Binding only the tag field on plain definitions shortened the first scan in an initial comparison. In the pooled measurements the first complete list still took longer with zero, one or four additional definitions. The first unused list with zero added definitions also took slightly longer. At 1,024 definitions, the median first complete scan fell from 117.42 to 49.71 µs and the first unused scan from 129.54 to 41.58 µs. These results measure tag discovery alone.

## Listing service IDs

[Container::getServiceIds()](../src/Symfony/Component/DependencyInjection/Container.php) starts with `service_container`, then reads file factories, method factories, aliases and loaded services in that order. The first occurrence wins. An ID repeated at index 3 leaves a gap, so the next distinct ID keeps index 4. [ContainerBuilder](../src/Symfony/Component/DependencyInjection/ContainerBuilder.php) places definitions and builder aliases before the surviving parent IDs. PHP's `array_merge` closes the gaps in the parent list before the builder removes its own duplicates. That second removal can leave new gaps.

[Rust](src/dependency_injection/service_ids.rs) uses the earlier maps to check membership. A position counter handles both sets of gaps without materializing the intermediate lists. The [Zend bridge](src/zend_bridge.c) copies string keys, converts integer keys to signed decimal strings and returns a new PHP array. Reading the list never initializes or retains any service. The maps stay live and changes between calls are visible.

The bridge checks the original properties and the exact builder class. A custom `getDefinitions()`, a hooked property or a lazy container takes the PHP path. The native helper returns `null` for the ordinary PHP path and `false` when that path must keep the global functions already selected by an earlier call. This preserves namespace lookup even if an application declares a local function later. Direct probes cannot bind either method. Only fixed names are interned at startup. The method bindings reset on each request.

### Service ID listing checks

[Seven tests](tests/ListedServiceIdsTest.php) cover both orders, append positions, moving the built-in definition, binary and numeric IDs, object lifetime, overrides and hooks. The [integration probe](integration/di-listed-service-ids.php) checks live and compiled builders, early and late local functions, invalid inputs and unavailable `strval`. Inverting the root duplicate check in an isolated extension failed five original and five new tests with and without preload.

All 16 DependencyInjection reports agreed on 2,247 cases, 4,974 assertions and 10 existing skips on macOS arm64 with PHP 8.5.6 and debug PHP 8.5.14. The reference, PHP adapter and extension agreed on 1,024 generated containers, 18 service ID traces and 13 lifetime traces. Six PHP-FPM workers each served 12 requests with 128 containers per request. The three dump layouts produced identical PHP files and 480 matching responses per backend across both preload modes.

### Service ID listing measurements

Run the [benchmark](benchmarks/di-listed-service-ids.php) with CLI OPcache. Repeat with `--preload-compiler` to preload the compiler.

```sh
python3 rust/tools/benchmark-json-controller.py --container-listed-service-ids --extension "$extension" --rounds 31 --iterations 32768
```

Each cell gives the median time in microseconds for one repeated call over 31 rounds on PHP 8.5.6. The size counts entries added to the original container. The [runner](tools/benchmark-json-controller.py) compares against PHP at `42c5c3beed`. The last column gives the reduction in time against the preceding extension at `bce9a6c73d` in a separate run without compiler preload.

| Case | PHP | Rust | PHP preloaded | Rust preloaded | Time saved vs previous extension |
| --- | ---: | ---: | ---: | ---: | ---: |
| builder 0 | 0.33 | 0.09 | 0.33 | 0.09 | +72.06% |
| runtime 0 | 0.15 | 0.07 | 0.15 | 0.07 | +53.34% |
| builder 1 | 0.37 | 0.10 | 0.37 | 0.10 | +72.35% |
| runtime 1 | 0.23 | 0.09 | 0.23 | 0.09 | +60.67% |
| builder 4 | 0.47 | 0.12 | 0.48 | 0.12 | +74.77% |
| runtime 4 | 0.35 | 0.12 | 0.35 | 0.12 | +66.58% |
| builder 64 | 2.43 | 0.53 | 2.44 | 0.53 | +78.65% |
| runtime 64 | 2.48 | 0.61 | 2.47 | 0.61 | +75.84% |
| builder 256 | 8.54 | 1.83 | 8.56 | 1.83 | +78.57% |
| builder 1024 | 32.36 | 6.88 | 32.44 | 6.88 | +78.76% |
| aliases 1024 | 36.08 | 9.27 | 35.59 | 9.22 | +74.16% |
| runtime 1024 | 35.66 | 8.27 | 35.88 | 8.27 | +76.74% |
| loaded 1024 | 45.63 | 14.02 | 45.86 | 14.00 | +69.55% |
| overlap 1024 | 76.18 | 13.55 | 77.30 | 13.57 | +82.34% |
| mixed 1024 | 101.30 | 23.11 | 101.14 | 23.09 | +77.27% |
| numeric 1024 | 52.26 | 17.82 | 52.20 | 17.79 | +65.89% |
| sparse 1024 | 22.35 | 4.72 | 22.27 | 4.73 | +78.88% |
| hidden 1024 | 32.36 | 7.09 | 32.53 | 7.08 | +78.28% |
| duplicates 1024 | 66.85 | 23.78 | 66.40 | 23.70 | +64.62% |

The 52 repeated calls took 53.80% to 82.22% less time than PHP without compiler preload and 53.41% to 82.44% less with it. Against the previous extension, time fell by 53.34% to 82.34%. The 48 bulk definition and 48 alias import scenarios also remained faster than the PHP reference.

A separate PHP-FPM check used one preloaded worker per backend and 121 requests per case after three warmups. Each request built a fresh container outside the timer and timed its first call separately from the next 64 calls. The runtime cases here use loaded services. The CLI runtime cases above use method factories.

| Case | First PHP (µs) | First Rust (µs) | Repeated PHP (µs) | Repeated Rust (µs) |
| --- | ---: | ---: | ---: | ---: |
| builder 0 | 1.584 | 1.250 | 0.339 | 0.096 |
| runtime 0 | 0.959 | 1.333 | 0.160 | 0.076 |
| builder 1 | 1.833 | 1.375 | 0.378 | 0.107 |
| runtime 1 | 1.166 | 1.250 | 0.239 | 0.099 |
| builder 4 | 1.875 | 1.375 | 0.480 | 0.127 |
| runtime 4 | 1.125 | 1.042 | 0.350 | 0.127 |
| builder 64 | 3.667 | 1.542 | 2.453 | 0.532 |
| runtime 64 | 3.458 | 1.667 | 2.514 | 0.692 |
| builder 1024 | 34.042 | 7.917 | 32.206 | 6.895 |
| runtime 1024 | 37.167 | 9.958 | 36.466 | 9.585 |

Checking properties and function bindings on the first call still costs more than PHP for an empty runtime container and for one loaded service. At 1,024 entries, the first call fell from 34.04 to 7.92 µs for a builder and from 37.17 to 9.96 µs for a runtime container. These timings isolate enumeration. They cannot establish a speedup for a whole application.

## Registering definitions in bulk

[ContainerBuilder::addDefinitions()](../src/Symfony/Component/DependencyInjection/ContainerBuilder.php) accepts every valid definition, including the built-in service and entries tagged `container.excluded`. Only [merge](#importing-service-definitions) checks for exclusions. The distinction matters when a bundle restores user definitions. [InlineServiceDefinitionsPass](../src/Symfony/Component/DependencyInjection/Compiler/InlineServiceDefinitionsPass.php) also calls `setDefinitions()` to replace the definitions in a working copy.

The [Rust planner](src/dependency_injection/extension_merge.rs) validates keys and checks the class of each value without inspecting tags or initializing lazy objects. It shares the conflict checks used for [aliases](#importing-service-aliases). The maps remain in Zend. The planner finishes reading them before any PHP write.

| Result of `symfony_rust_bulk_definitions` | Action in PHP |
| --- | --- |
| True | Use array union when entries are new or identical and no aliases or removal markers need clearing. |
| False | Remove the conflicting alias and removal marker and assign the definition in order. |
| Null | Call `setDefinition()` on each entry so that overrides, callbacks, exceptions and earlier writes remain observable. |

An empty addition succeeds even on a compiled container. A reset drops the old definitions before planning. The original setter handles compiled containers, invalid input, references, custom builders, missing builtins and replacements that could invoke application code through a destructor or a weak key. Incoming subclasses and lazy definitions need only satisfy the setter's type declaration.

### Bulk definition checks

[Seven tests](tests/BulkDefinitionsTest.php) cover sparse snapshots, child definitions, lazy objects, exclusion tags, compiled containers, partial writes and reentrant destruction. The [integration probe](integration/di-bulk-definitions.php) checks the three decisions, including a disabled `strcspn`. Forcing union on replacements in a separate build failed two original tests, `testEnvOfExtensionDefinitionReplacedByUserDefinitionIsCounted` and `YamlFileLoaderTest::testExtensions`, plus the new `testExcludedServicesReplaceDefinitionsAndAliases` in both preload modes.

On macOS arm64, 16 reports from PHP 8.5.6 and debug PHP 8.5.14 matched all 2,247 DI cases, 4,974 assertions and ten skips. Pinned PHP, working PHP and native execution agreed on 1,024 generated containers, nine array cursor and order checks and 13 lifetime traces. Six persistent PHP-FPM workers each handled 12 requests with 128 containers per request. All three cache layouts produced identical generated PHP and 480 matching controller responses per backend across both preload modes.

### Bulk definition measurements

Run the [benchmark](benchmarks/di-bulk-definitions.php) with `python3 rust/tools/benchmark-json-controller.py --container-bulk-definitions --extension "$extension" --rounds 31 --iterations 4096`. Repeat with `--preload-compiler`. Each size includes nine addition scenarios, two resets and an addition followed by full compilation. The copy case passes the builder's own snapshot, including `service_container`, to `setDefinitions()`. Preparation and checks run outside the timer.

The table shows selected medians in microseconds against PHP at `42c5c3beed`. The last column compares a separate run without preload against the preceding builder and extension at `6b43ffcfe4`.

| Definitions | PHP | Native | PHP preload | Native preload | Saved vs preceding extension |
| --- | ---: | ---: | ---: | ---: | ---: |
| fresh 4 | 0.66 | 0.18 | 0.60 | 0.15 | +74.44% |
| replace 4 | 0.97 | 0.72 | 0.84 | 0.59 | +25.81% |
| alias 4 | 0.80 | 0.51 | 0.66 | 0.41 | +36.93% |
| excluded 4 | 0.96 | 0.69 | 0.82 | 0.59 | +25.97% |
| reset 4 | 0.89 | 0.31 | 0.75 | 0.26 | +64.61% |
| mixed 64 | 12.81 | 7.69 | 10.63 | 6.63 | +35.88% |
| sparse 256 | 28.27 | 3.82 | 23.57 | 3.26 | +85.80% |
| fresh 1024 | 171.15 | 25.99 | 141.98 | 22.09 | +83.63% |
| replace 1024 | 226.69 | 158.90 | 186.46 | 127.48 | +29.50% |
| alias 1024 | 196.90 | 119.46 | 162.38 | 96.19 | +38.27% |
| excluded 1024 | 228.21 | 159.32 | 189.78 | 128.64 | +29.55% |
| removed 1024 | 181.42 | 95.87 | 150.42 | 82.24 | +43.49% |
| numeric 1024 | 191.73 | 17.61 | 161.71 | 14.52 | +90.56% |
| sparse 1024 | 115.33 | 17.05 | 95.49 | 14.59 | +84.04% |
| mixed 1024 | 204.80 | 123.72 | 171.86 | 108.44 | +34.94% |
| reused 1024 | 166.48 | 28.11 | 138.56 | 23.70 | +82.10% |
| reset 1024 | 168.51 | 21.09 | 141.04 | 18.04 | +86.47% |
| copy 1024 | 172.03 | 24.35 | 143.08 | 19.25 | +85.57% |
| compile 4 | 1,050.65 | 657.76 | 690.83 | 494.58 | +0.92% |
| compile 64 | 2,664.54 | 1,057.40 | 2,090.58 | 867.96 | +3.71% |
| compile 256 | 7,952.02 | 2,582.73 | 6,382.50 | 2,014.88 | +5.09% |
| compile 1024 | 32,356.71 | 8,410.46 | 24,182.83 | 6,680.81 | +5.49% |

All 48 cases took less time than pinned PHP, with median reductions of 25.42% to 91.30% without preload and 28.11% to 91.02% with preload. Against the previous extension, adding 1,024 new definitions took 83.63% less time. Including compilation reduced the gain to 5.49%. With just four services, the 0.92% difference including compilation is too small to establish a reliable improvement. Compare implementations within each run because machine load varied between runs.

## Importing service aliases

[ContainerBuilder::addAliases()](../src/Symfony/Component/DependencyInjection/ContainerBuilder.php) also handles aliases from `merge()` and `setAliases()`. The [Rust planner](src/dependency_injection/extension_merge.rs) checks IDs, targets and collisions in insertion order. It compares integer keys with their decimal spelling for the self-reference check. A string such as `01` remains distinct from `1`. Rust returns its decision before PHP changes the builder or runs a callback.

| Result of `symfony_rust_alias_imports` | Work in PHP |
| --- | --- |
| True | Use array union for new aliases and identical objects that leave definitions and removal markers untouched. |
| False | Visit entries in order. Construct an alias for a string target before clearing the matching definition and removal marker. Preserve existing positions on replacement. |
| Null | Call the original setter for every entry. Earlier writes remain visible if a later entry throws. |

The [Zend bridge](src/zend_bridge.c) checks the builder layout and leaves the first autoload of `Alias` to PHP. It checks the bindings of `is_string`, `strlen` and `strcspn` again when the function table grows. Custom builders, casts, lazy objects, invalid IDs, self-references and references use the original setters. The same restriction applies when releasing an old value could invoke a destructor through nested objects or weak keys.

### Alias import checks

[Seven tests](tests/AliasImportsTest.php) cover object identity, reset, numeric keys, collisions, reference rebinding, custom setters, destruction and errors. The [integration probe](integration/di-alias-imports.php) checks both plans, first autoload and a disabled `is_string`. An early version silently accepted an alias with this function disabled. The original PHP error now occurs before any write. A separate build forcing array union on replacements failed `testEnvOfExtensionDefinitionReplacedByUserAliasIsCounted` and `testOrderedWritesReplaceDefinitionsAliasesAndRemovedIds` with and without preload.

On macOS arm64, PHP 8.5.6 and debug PHP 8.5.14 matched 2,247 DependencyInjection cases, 4,974 assertions and ten skips across 16 reports. Pinned PHP, working PHP and the native extension agreed on 1,024 generated containers, 22 alias traces, nine array order and cursor checks and 13 lifetime traces. Six PHP-FPM workers each handled 12 requests with 128 builders per request. Three container layouts produced identical files and 480 controller responses per backend matched across both preload modes.

### Alias import measurements

Run the [benchmark](benchmarks/di-alias-imports.php) with `python3 rust/tools/benchmark-json-controller.py --container-alias-imports --extension "$extension" --rounds 31 --iterations 4096`. Repeat with `--preload-compiler`. Each size has nine `addAliases()` cases, one reset, one merge and one merge followed by compilation. Setup and consistency checks run outside the timer. The table shows selected medians in microseconds against PHP at `42c5c3beed`. The last column compares a separate run without preload against `00a6230520`.

| Aliases | PHP | Native | PHP preload | Native preload | Saved vs preceding extension |
| --- | ---: | ---: | ---: | ---: | ---: |
| fresh 4 | 0.69 | 0.19 | 0.69 | 0.19 | +73.00% |
| replace 4 | 0.71 | 0.45 | 0.71 | 0.45 | +36.89% |
| service 4 | 0.91 | 0.67 | 0.91 | 0.67 | +27.89% |
| strings 4 | 0.87 | 0.56 | 0.86 | 0.56 | +35.71% |
| merge 4 | 1.33 | 0.85 | 1.34 | 0.85 | +37.95% |
| mixed 64 | 11.43 | 6.95 | 11.43 | 6.97 | +39.21% |
| sparse 256 | 26.45 | 3.91 | 26.47 | 3.89 | +85.35% |
| fresh 1024 | 156.51 | 23.85 | 155.91 | 22.83 | +84.66% |
| replace 1024 | 167.27 | 91.68 | 166.99 | 91.39 | +45.19% |
| service 1024 | 207.96 | 138.86 | 207.02 | 137.50 | +33.22% |
| strings 1024 | 192.34 | 113.12 | 192.18 | 113.12 | +41.14% |
| removed 1024 | 163.36 | 86.32 | 163.03 | 86.02 | +47.25% |
| numeric 1024 | 173.12 | 18.67 | 172.54 | 18.64 | +89.24% |
| sparse 1024 | 106.43 | 16.94 | 106.26 | 16.77 | +84.14% |
| mixed 1024 | 183.27 | 111.85 | 182.72 | 111.44 | +38.85% |
| reused 1024 | 155.67 | 31.48 | 155.27 | 31.29 | +79.79% |
| reset 1024 | 155.90 | 23.35 | 155.32 | 23.35 | +84.97% |
| merge 1024 | 156.84 | 24.02 | 156.34 | 23.76 | +84.63% |
| compile 4 | 753.23 | 553.07 | 666.97 | 495.06 | +1.98% |
| compile 64 | 1,023.56 | 636.65 | 934.79 | 572.35 | +6.66% |
| compile 256 | 1,915.77 | 831.65 | 1,811.12 | 781.12 | +12.86% |
| compile 1024 | 5,545.77 | 1,739.71 | 5,381.46 | 1,645.58 | +19.65% |

All 48 cases took less time than pinned PHP in both modes and less than the preceding extension without preload. The improvement ranged from 26.57% to 89.45% against PHP without preload and from 25.77% to 89.47% with preload. A separate check with a single alias found no consistent gain for a full merge replacing one service (856 ns for PHP and 864 ns for the extension). The isolated import took 242 ns and 212 ns respectively. Application timings also include work outside these imports.

## Importing service definitions

[ContainerBuilder::merge()](../src/Symfony/Component/DependencyInjection/ContainerBuilder.php) processes the built-in `service_container` through PHP first. Replacing the old definition can run a destructor, change a tag on a later service or compile the target. The [Rust planner](src/dependency_injection/extension_merge.rs) reads the live destination after that call. It checks the source in insertion order, including integer IDs and holes. It borrows both maps only until the decision returns.

| Result of `symfony_rust_definition_imports` | Work in PHP |
| --- | --- |
| True | Use array union. Each remaining entry either adds a new service without clearing an alias or removal marker, or keeps an existing definition because the imported one is excluded. |
| False | Walk the original entries and check exclusions. For each replacement clear the alias and removed ID, then write the definition at its original position. |
| Null | Keep calling the original setters in order, including any validation errors and callbacks. |

The [bridge](src/zend_bridge.c) checks the builder layout and refuses direct writes if the container is compiled or a displacement could invoke PHP. A weak key can own a destructor through a `WeakMap`. Objects with dynamic properties, nested arguments, references or custom destructors therefore use the original setters. PHP also handles custom builders, unresolved service lookups, lazy objects and a namespace override for `strcspn`. The imported array is released before reading aliases. The last loop value survives through alias and parameter processing, including when that value was excluded.

### Definition import checks

[Seven tests](tests/DefinitionImportsTest.php) exercise snapshots, collisions, a changing exclusion tag, weak keys, reference rebinding, lifetime and a late invalid ID. The [direct probe](integration/di-definition-imports.php) checks both plans and fallback. An isolated build that used array union for all direct replacements failed three original tests and one new test with and without preload. The original failures were `testMerge`, `testMergeWithExcludedServices` and `testEnvOfExtensionDefinitionReplacedByUserDefinitionIsCounted`.

On macOS arm64, PHP 8.5.6 and debug PHP 8.5.14 matched 2,247 DependencyInjection cases, 4,974 assertions and ten skips in 16 reports. Pinned PHP, working PHP and the native extension agreed on 28 import traces, 13 lifetime traces and 1,024 generated container pairs. Six PHP-FPM workers each handled 12 requests with 128 merges per request. Three layouts of generated container files matched byte for byte, with 480 matching controller responses per backend across both preload modes.

### Definition import measurements

Run the [benchmark](benchmarks/di-definition-imports.php) with `python3 rust/tools/benchmark-json-controller.py --container-definition-imports --extension "$extension" --rounds 31 --iterations 4096`. Repeat with `--preload-compiler`. The 44 merge cases time the complete call including aliases, parameters and resource tracking. The four compile cases include a full compilation after the merge. Construction and verification run outside the timer. Values are medians in microseconds against PHP at `42c5c3beed`. The last column compares a separate run without preload against the preceding builder and extension at `fe045f7681`.

| Services | PHP | Native | PHP preload | Native preload | Saved vs preceding extension |
| --- | ---: | ---: | ---: | ---: | ---: |
| fresh 4 | 1.36 | 0.97 | 1.37 | 0.96 | +28.35% |
| excluded 4 | 1.01 | 0.99 | 1.02 | 0.99 | +2.06% |
| replace 4 | 1.60 | 1.52 | 1.63 | 1.51 | +5.33% |
| aliases 4 | 1.46 | 1.35 | 1.48 | 1.35 | +7.79% |
| overlap 4 | 1.39 | 1.36 | 1.40 | 1.38 | +1.58% |
| fresh 64 | 11.27 | 2.77 | 11.51 | 2.74 | +75.49% |
| populated 256 | 43.63 | 11.90 | 44.57 | 11.88 | +72.67% |
| fresh 1024 | 172.39 | 33.20 | 176.19 | 32.92 | +80.44% |
| numeric 1024 | 186.81 | 25.94 | 191.71 | 26.00 | +86.10% |
| sparse 1024 | 115.74 | 22.31 | 117.91 | 22.18 | +80.51% |
| excluded 1024 | 75.21 | 39.94 | 75.36 | 40.00 | +47.74% |
| mixed 1024 | 149.36 | 38.48 | 151.42 | 38.59 | +74.02% |
| replace 1024 | 230.07 | 176.65 | 230.20 | 177.96 | +21.30% |
| aliases 1024 | 202.72 | 145.51 | 205.72 | 145.28 | +27.49% |
| removed 1024 | 191.36 | 130.25 | 194.23 | 129.80 | +30.62% |
| missing 1024 | 301.50 | 182.10 | 302.65 | 185.13 | +26.19% |
| overlap 1024 | 243.65 | 190.00 | 245.96 | 190.84 | +15.24% |
| compile 4 | 791.27 | 624.27 | 722.97 | 541.68 | -0.37% |
| compile 64 | 2,102.79 | 936.81 | 2,084.77 | 941.67 | +0.59% |
| compile 256 | 6,384.54 | 2,144.42 | 6,440.48 | 2,149.02 | +1.44% |
| compile 1024 | 23,982.42 | 7,030.56 | 24,259.56 | 7,071.04 | +2.12% |

The initial implementation only used array union. Four replaced services took 10.55% longer than PHP and four colliding aliases took 11.46% longer in a separate diagnostic run. The ordered write path checks for plain values before bypassing setters. A 24-round comparison of two loop variants also found that continuing immediately after a direct write reduced the median for four overlapping services from 1.402 to 1.380 µs.

The final 48 cases used 1.52% to 86.12% less time than PHP without preload and 1.72% to 86.44% less with it. All 44 merge cases also beat the previous extension, by 1.58% to 86.10%. In the same comparison the time saved on merge plus compilation ranged from -0.37% to +2.12%. Full compilation includes earlier optimizations. All 16 [extension restoration](benchmarks/di-extension-merge.php) and 30 [finalization cases](benchmarks/di-compile-finalization.php) improved against PHP. The application performance gate remains open.

## Tracking lazy definitions

[ContainerBuilder](../src/Symfony/Component/DependencyInjection/ContainerBuilder.php) checks for lazy definitions after all compiler passes have run and before freezing the parameter bag. When resource tracking is enabled, [Rust](src/dependency_injection/pass_resources.rs) selects one key at a time. The [Zend bridge](src/zend_bridge.c) only skips an initialized, exact `Definition` with an ordinary false lazy flag. The last live key is visited even if it is eager. This preserves the lifetime of the last PHP variable through parameter resolution.

The builder keeps one snapshot of the original table. Newly inserted services stay outside the loop and removing a service does not erase its pending visit. Objects in that snapshot remain live. PHP executes `isLazy()` on selected entries and calls `getReflectionClass()` in its original scope. The [scanner](src/dependency_injection.rs) resumes after the previous key, checking flags again because reflection can mark a later definition lazy, change its class or stop resource tracking. After a referenced element, the very next live key is visited even if it is eager. Overwriting the loop variable can run a destructor that changes the next flag.

The cursor returns an integer or string key, including zero, or null at the end. A false initial result selects PHP traversal for observers or frequent calls. To estimate their cost before calling user code, Rust checks for at least two more candidates among the next seven live entries. It retains no flags or keys across PHP calls. A second traversal can never start halfway through the first one. The PHP snapshot is released in a `finally` block, including on exceptions.

### Resource tracking checks

[Six additional tests](tests/TrackedDefinitionsTest.php) cover live mutations, replacement, disabled tracking, references, exceptions and uninitialized objects. The [direct probe](integration/di-tracked-definitions.php) checks packed and sparse keys, reference handling, ordinary reads and the initial choice of traversal. In a separate build, suppressing a required visit failed `testCompilesClassDefinitionsOfLazyServices`, `testLazyLoadedService` and all six added tests, with and without preloading.

On macOS arm64, PHP 8.5.6 and debug PHP 8.5.14 matched the original 2,247 DependencyInjection cases, 4,974 assertions and ten skips across 16 reports. The 19 tracking traces, 13 lifetime traces and 1,024 generated containers matched pinned PHP, working PHP and the native backend. Each of six persistent PHP-FPM workers ran 12 requests compiling 128 containers per request. Three generated cache layouts with and without preload produced identical files and 480 matching controller responses per backend.

### Lazy definition measurements

Run the [benchmark](benchmarks/di-tracked-definitions.php) with `python3 rust/tools/benchmark-json-controller.py --container-tracked-definitions --extension "$extension" --rounds 31 --iterations 4096`. Repeat with `--preload-compiler`. The 36 tracking cases measure compilation with an empty merge pass, resource registration and parameter freezing. Four full compilations use all standard passes with every sixteenth service lazy. The benchmark checks reflected classes, removed IDs and service retrieval outside the timer.

Medians are in microseconds for 31 alternating rounds against PHP at `42c5c3beed`. The final column compares a separate run without preload against the preceding builder and extension at `e35f2d8a82`.

| Services | PHP | Native | PHP preload | Native preload | Saved vs preceding extension |
| --- | ---: | ---: | ---: | ---: | ---: |
| ordinary 4 | 25.15 | 21.55 | 25.04 | 21.46 | -1.99% |
| first 4 | 26.17 | 21.84 | 25.63 | 21.79 | -3.32% |
| ordinary 64 | 29.58 | 22.45 | 30.12 | 22.57 | +7.79% |
| middle 256 | 45.17 | 25.84 | 45.17 | 26.99 | +14.21% |
| last 256 | 45.08 | 26.40 | 44.76 | 26.09 | +13.02% |
| ordinary 1024 | 104.44 | 39.30 | 104.62 | 39.62 | +35.94% |
| numeric 1024 | 106.50 | 54.98 | 107.00 | 56.52 | +20.79% |
| sparse 1024 | 86.08 | 46.61 | 87.41 | 47.70 | +20.41% |
| every16 1024 | 114.50 | 55.60 | 116.15 | 57.56 | +26.79% |
| alternate 1024 | 195.43 | 154.76 | 194.42 | 156.81 | +0.43% |
| all 1024 | 287.95 | 249.57 | 287.48 | 252.72 | -1.21% |
| compile 4 | 717.53 | 503.92 | 715.93 | 512.50 | +0.53% |
| compile 64 | 2,039.21 | 887.35 | 2,060.75 | 878.23 | +1.23% |
| compile 256 | 6,292.10 | 2,085.94 | 6,303.00 | 2,085.33 | -0.65% |
| compile 1024 | 23,107.50 | 6,825.19 | 23,307.04 | 6,867.52 | +0.23% |

The first traversal crossed the extension boundary for every lazy service and took 4.2% longer than PHP with 1,024 lazy definitions in a nine-round probe. The initial frequency check reduced that case to 249.57 µs against 287.95 µs for PHP in the 31-round comparison. All 40 cases ran faster than PHP, by 11.76% to 70.46% without preload and 12.09% to 70.53% with it. These gains include earlier compiler changes. The 30 finalization cases and six compiler resource cases also improved against PHP.

Against the preceding extension, 1,024 ordinary services saved 35.94% and one lazy service every sixteen saved 26.79% at that size. All-lazy runs at 256 and 1,024 cost 1.30% and 1.21% more. Four-service workloads took up to 3.32% longer. Two alternative loop endings that checked the last key in PHP gave inconsistent results over 24 rotating rounds. A separate 32-round comparison measured a maximum slowdown of 1.92% among five four-service cases. The full compiler changed by less than 1.3% either way. The component performance gate remains open.

## Finalizing private services and aliases

After parameter resolution, [ContainerBuilder](../src/Symfony/Component/DependencyInjection/ContainerBuilder.php) records private service and alias IDs in the removed table. [Rust](src/dependency_injection/service_ids.rs) walks definitions in insertion order, then only aliases whose keys did not occur in the first table. Even a public definition shadows a private alias. This avoids allocating the PHP array union. [Visibility selection](src/dependency_injection/service_ids.rs) skips a leading dot before reading the visibility flag. Numeric keys, including negative integers, have no such prefix. The Rust writer duplicates existing flags on the first change. A string key known to be missing uses a direct insert. Existing positions and unrelated removals are preserved. [PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) shares this operation. It binds the PHP export functions once at the first visible ID, keeping the regular expression call and the fallback for custom functions.

Only exact, initialized definitions and aliases with ordinary boolean visibility use this path. A callback, lazy object, observer, referenced output slot or unexpected value causes the unpublished result to be discarded. PHP then performs the original traversal, so a callback can inspect earlier removals, change later services or throw with the expected partial state. The last visited value remains bound through function exit. If parameter resolution replaced the previous loop's final definition, PHP also retains the original assignment order because that assignment can release the object and run its destructor.

With resource tracking disabled, the builder keeps the last definition across parameter resolution without walking every service. The tracked loop still calls `isLazy()` and reflects lazy classes in PHP. Compiler passes, parameter freezing, Doctrine and Twig keep their existing interfaces.

### Private service flags in Rust

The [writer](src/dependency_injection/service_ids.rs) replaces the C helper previously shared by the two paths. A scan that changes no flags allocates no replacement table. The first write creates a Zend-owned candidate. Rust owns the candidate until the scan succeeds and releases it on early return. The existing PHP functions, their argument metadata and observer checks remain in the [Zend bridge](src/zend_bridge.c).

The writer reserves up to 128 slots for an empty table with an untouched append index. PHP can retain a numeric index after every element has been deleted. For example, deleting key 128 and then inserting key 9 followed by 32 string keys leaves the next append at 129. Reserving a larger packed table changed that result to 10 in an earlier build. The writer uses Zend's ordinary copy operation when the table has a numeric history.

The unsafe calls in this path look up borrowed buckets and write to a separate table. The definition scan and the ordered union both visit each key once. This makes a direct insert valid for a missing string key. A previous true flag needs no write. Only a plain false flag may be overwritten. Application references and objects defer to PHP.

### Finalization checks

The [five additional tests](tests/CompileFinalizationTest.php) check insertion order, exceptions, mutable flags and destructor timing. The [integration probe](integration/di-compile-finalization.php) exercises the native entry directly with packed and sparse arrays, shadowed keys, binary strings, lazy objects and references. A separate build that deliberately skipped private IDs failed both upstream tests `testEnvInId` and `testPrivateServiceUser` and two additional tests, with and without preload.

On macOS arm64, PHP 8.5.6 and debug PHP 8.5.14 produced matching reports for 2,247 DI cases, 4,974 assertions and ten unchanged skips, including compiler preload. The same 13 lifecycle traces and 1,024 generated containers matched pinned PHP, the working PHP implementation and native execution. Six PHP-FPM workers each handled 12 requests building 128 containers per request. Three cache layouts with and without preload produced identical PHP files and 480 matching controller responses per backend.

The [additional builder tests](tests/BuilderFinalStateTest.php) cover numeric history, growth with existing flags, destructor order and uninitialized state after parameter resolution. A [JIT probe](integration/di-builder-final-state.php) calls both entry points directly and through variable functions, including binary keys and rejected writes. A local comparison matched PHP on 2,048 generated inputs in each of four configurations, with and without preload on release and debug PHP. After warmup, 60,000 calls in each process showed no change in `memory_get_usage()`. This measures the PHP allocator only.

### Rust writer measurements

After moving writes from C to Rust, all 70 local medians were faster than PHP at `42c5c3beed`. For finalization, 30 cases saved 22.56% to 88.51% without preload and 12.65% to 89.11% with compiler preload. For [tracking](benchmarks/di-tracked-definitions.php), 40 cases saved 7.23% to 71.72% without preload and 11.64% to 70.91% with compiler preload. Both comparisons used macOS arm64, PHP 8.5.6, 31 alternating rounds and an iteration budget of 4,096. The results include earlier changes to the compiler.

To isolate this change, a separate comparison ran the finalization workload with each extension and its own builder, 31 alternating rounds, an iteration budget of 8,192 and no preload. The first combined scan regressed on public services. Splitting the definition and alias loops removed the alias check from every definition. Compared with `3970dbbf0a`, 21 of 30 medians improved. Nine took up to 4.11% longer, including containers with many existing removals. Small differences can vary between runs.

| Workload | Previous extension (µs) | Rust writer (µs) | Time saved |
| --- | ---: | ---: | ---: |
| mixed 64 | 1.64 | 1.45 | +11.63% |
| private 256 | 4.14 | 3.27 | +20.84% |
| aliases 256 | 4.92 | 4.43 | +10.05% |
| public 256 | 2.11 | 1.92 | +9.19% |
| hidden 256 | 1.30 | 1.32 | -1.20% |
| numeric 256 | 3.83 | 3.01 | +21.42% |
| removed 256 | 6.21 | 6.47 | -4.11% |
| compile 256 | 2133.65 | 2147.65 | -0.66% |

### Finalization measurements

Run the [workload](benchmarks/di-compile-finalization.php) with `python3 rust/tools/benchmark-json-controller.py --container-compile-finalization --extension "$extension" --rounds 31 --iterations 4096`. Repeat with `--preload-compiler`. The first 27 cases time `compile()` with a no-op merge pass and no other passes, including parameter freezing and nine visibility or resource configurations for each size. The last three run the full compiler with two public consumers sharing every private service. Registration, service retrieval and correctness checks are outside the timer.

Medians below are in microseconds for 31 alternating local rounds. PHP is pinned to `42c5c3beed`. The preceding extension at `60bdc90d20` was measured in a separate paired run without preload using its own builder.

| Workload | PHP | Native | PHP preload | Native preload | Saved vs preceding extension |
| --- | ---: | ---: | ---: | ---: | ---: |
| private 4 | 1.67 | 0.91 | 1.61 | 0.88 | +24.15% |
| mixed 64 | 6.19 | 1.71 | 6.12 | 1.70 | +69.62% |
| mixed 256 | 20.96 | 4.23 | 20.90 | 4.13 | +79.28% |
| aliases 256 | 19.36 | 5.11 | 19.30 | 4.97 | +72.80% |
| removed 256 | 21.74 | 6.43 | 21.59 | 6.16 | +69.91% |
| numeric 256 | 17.57 | 3.94 | 17.53 | 3.91 | +76.77% |
| tracked 256 | 53.70 | 37.88 | 52.74 | 35.36 | +24.80% |
| compile 4 | 285.72 | 94.80 | 284.89 | 94.42 | -0.03% |
| compile 64 | 2,542.40 | 617.56 | 2,527.35 | 610.10 | -0.61% |
| compile 256 | 9,703.44 | 2,266.25 | 9,708.92 | 2,243.25 | +0.78% |

All 27 isolated medians improved against PHP by 4.43% to 88.07% without preload and 7.33% to 88.81% with it. The change saved 1.08% to 87.67% against the preceding extension without preload. Full compilation saved 66.82% to 76.89% against pinned PHP across both modes. Those larger gains include the other native compiler passes. Full compilation varied by less than one percent against the preceding extension. A second 31-round run at 131,072 iterations limited to full compilation measured savings of +0.54%, +0.80%, -0.09% for 4, 64 and 256 services respectively. The change in whole-compiler time is too small to establish a consistent speedup.

The first [service ID benchmark](benchmarks/di-service-ids.php) showed a one-service slowdown of 0.26% for private IDs and 0.41% for inline output against PHP. Caching extension availability made both slower. Direct insertion and binding the export calls once reduced the final medians to 182.90 ns and 662.42 ns against 187.56 ns and 780.14 ns for PHP. All 20 service ID cases, 27 tagged reference cases and six pass resource cases had lower medians than PHP in the final 31-round comparisons. In a separate 32-round rotation of pinned PHP, the initial implementation, the preceding extension and the revised code, one-service inline output took 13.75% less time than PHP and 14.52% less than the preceding extension. The private-only call took 1.65% less time than PHP and 0.74% more than the preceding extension. The four-service private-only call took 0.57% more than the preceding extension. These measurements cover container work. The component performance gate remains open.

## Compiler pass resources

During compilation, [ContainerBuilder](../src/Symfony/Component/DependencyInjection/ContainerBuilder.php) records each pass, its interfaces, its traits and its parent classes. In the default schedule we counted 143 file visits for 54 distinct files. The compiler interface appeared 53 times and the recursive base class appeared 32 times.

The [Rust planner](src/dependency_injection/pass_resources.rs) keeps the first and last visit to each of these two sources in a run of component passes. The first visit fixes the order in the resource collection. The last refreshes the file metadata. The default schedule marks 51 interface visits and 30 parent visits as candidates for reuse. Other passes break the run. The plan contains integer flags and expires before the compiler invokes the passes.

PHP checks that the local path still names a regular file with an existing resource. [Zend](src/zend_bridge.c) checks the exact resource class, lazy state, observer hooks, stream wrappers and filesystem restrictions. [Rust](src/dependency_injection.rs) checks for namespace overrides at each candidate visit. Overridden builders, traits, untracked files, vendor paths tracked through Composer and paths without a leading slash keep the original checks. This optimization leaves application passes, resource construction and invalidation in PHP.

### Verifying resource tracking

The [additional tests](tests/CompilerPassResourcesTest.php) check resource order, traits, application passes, disabled tracking, builder overrides and replacement of a preexisting file resource. The [integration runner](tools/test-event-dispatcher-integrations.py) also checks the native plan and an exception on the eighth call to a namespaced `file_exists`. Disabling only that guard in an isolated extension lost the exception. The original 2,247 DI cases still passed with their ten upstream skips, so the additional check covers a distinct behavior.

An independent traversal checked all 19,530 nonempty schedules of up to six entries chosen from ordinary, recursive, application, derived and lazy passes. The test ran on regular and debug PHP with OPcache off, with and without preload, and with tracing JIT in both preload modes. Each run left the lazy pass uninitialized and released all five objects. Another check compared 20 early and late namespace overrides in eight configurations against revision `59c06d6634`. With an override installed before compilation, all 106 interface file checks remained visible. Changing an isolated source file within the same timestamp invalidated its resource.

### Measuring compiler pass resources

The [compilation benchmark](benchmarks/di-pass-resources.php) checks registered files and services after each build. It measures only `compile()` on fresh builders with public services, an additional application pass or linked unshared pairs. The [runner](tools/benchmark-json-controller.py) extracts DependencyInjection and Config from the pinned commit with its original timestamp. Extracting a bare tree instead gave the PHP files the current timestamp and triggered extra hashing in `FileResource`.

```sh
python3 rust/tools/benchmark-json-controller.py --container-pass-resources --rounds 21 --iterations 1024 --extension "$SYMFONY_RUST_TEST_EXTENSION"
```

Measured on macOS arm64 with PHP 8.5.6, CLI OPcache and a release extension. The table shows median elapsed microseconds per compilation in 21 alternating rounds. Each round timed 32 fresh builders for four services and eight for 64 services after one warmup. The extension saved 14.03% to 16.84% against pinned PHP.

| Workload | Services | PHP µs | Rust µs | Elapsed saved |
| --- | ---: | ---: | ---: | ---: |
| public | 4 | 799.29 | 674.28 | 15.64% |
| public | 64 | 2145.06 | 1839.31 | 14.25% |
| custom | 4 | 781.67 | 663.75 | 15.09% |
| custom | 64 | 2123.20 | 1765.71 | 16.84% |
| pairs | 4 | 823.09 | 707.61 | 14.03% |
| pairs | 64 | 2567.47 | 2184.61 | 14.91% |

### First container build with resource tracking

A separate PHP-FPM run timed construction, service registration, compilation and the first dump together. It rotated the order of three persistent workers for pinned PHP, the previous extension at `59c06d6634` and this revision. The extension builds used Composer and the reference loaded the pinned component files. Each worker ran one warmup and 96 measured requests per configuration. All generated cache digests matched PHP. The serialized resource lists also matched the previous extension, whose source paths were comparable.

Times are median microseconds for the complete build. Percentages compare the current extension with pinned PHP. The last column isolates elapsed time for dumping the already compiled builder. Negative values indicate slower calls.

| Workload | Preload | Services | Cache | PHP µs | Previous µs | Current µs | Elapsed saved | CPU saved | Dump alone saved |
| --- | --- | ---: | --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Public | Off | 4 | single | 1499.4 | 1565.6 | 1376.4 | 8.20% | 7.88% | -8.66% |
| Public | Off | 4 | split | 1475.7 | 1498.1 | 1315.6 | 10.85% | 11.09% | -3.75% |
| Public | Off | 64 | single | 3767.3 | 3399.4 | 3312.0 | 12.08% | 12.34% | 10.96% |
| Public | Off | 64 | split | 3843.4 | 3443.5 | 3275.0 | 14.79% | 14.73% | 10.92% |
| Public | On | 4 | single | 1374.4 | 1418.4 | 1237.5 | 9.96% | 10.01% | -10.15% |
| Public | On | 4 | split | 1492.2 | 1522.2 | 1323.3 | 11.32% | 10.86% | -2.82% |
| Public | On | 64 | single | 3735.4 | 3351.8 | 3221.1 | 13.77% | 14.06% | 11.33% |
| Public | On | 64 | split | 3861.5 | 3541.1 | 3294.7 | 14.68% | 15.06% | 11.48% |
| Pairs | Off | 4 | single | 1586.8 | 1615.3 | 1417.9 | 10.65% | 9.89% | -14.47% |
| Pairs | Off | 4 | split | 1719.2 | 1694.8 | 1471.2 | 14.43% | 12.21% | -8.44% |
| Pairs | Off | 64 | single | 4699.4 | 4247.6 | 4070.9 | 13.37% | 14.53% | 13.00% |
| Pairs | Off | 64 | split | 4976.9 | 4246.9 | 4139.8 | 16.82% | 16.10% | 12.41% |
| Pairs | On | 4 | single | 1632.1 | 1668.4 | 1443.8 | 11.54% | 11.42% | -9.60% |
| Pairs | On | 4 | split | 1834.0 | 1789.1 | 1575.0 | 14.12% | 14.58% | -10.20% |
| Pairs | On | 64 | single | 4761.5 | 4255.5 | 4069.4 | 14.53% | 15.58% | 11.84% |
| Pairs | On | 64 | split | 4734.7 | 4148.5 | 3984.1 | 15.85% | 15.98% | 12.76% |

For four services, the complete build saved 8.20% to 14.43% against PHP and saved 11.97% to 13.46% against the previous extension. For 64 services it saved 12.08% to 16.82% against PHP and saved 2.52% to 6.96% against the previous extension. The first dump alone took 2.82% to 14.47% longer with four services and saved 10.92% to 13.00% with 64. The small first dump and the wider component performance gate remain open.

## Constructor and factory buffers

The [instance renderer](src/dependency_injection/instance_expressions.rs) now validates the first constructor or static factory without allocating a second expression. PHP has already generated that expression to bind the functions it calls. When the same path runs again, Rust writes the [qualified class](src/dependency_injection/literal_class.rs) directly into the output buffer. The renderer reserves room for the method and a short argument list. Invalid names still return control to PHP. The class and method limits remain 4096 bytes each. The argument limit is 4096 and the whole expression must fit in 1 MiB.

The new Rust tests compare validation and rendering for every possible byte at the start of a class segment or method and exercise both length limits. In separate PHP processes, 12 late namespace overrides produced 18,648 results matching the previous extension in each of ten configurations. This covered regular and debug PHP with OPcache off, with and without preload, and with tracing JIT in both preload modes.

A build with an extra space after `new` in the native renderer passed the original DI suite but failed three [additional tests](tests/InstanceExpressionsTest.php). The [controller](integration/di-instance-expressions-controller.php) rejected its cache with and without preload. With the correct build all eight generated files matched pinned PHP byte for byte. The PHP sources and all existing tests stayed unchanged.

### Measuring constructor and factory buffers

The direct measurements compare the previous extension at `8e79cbd9e7` and this revision on a busy macOS arm64 host with PHP 8.5.6. Each row shows median user CPU nanoseconds per call over 41 alternating rounds of 32,768 invocations with CLI OPcache. Binding checks pass null for the arguments. Emission uses an empty list or three rendered arguments. The long name contains 36 namespace separators. Positive percentages mean less time.

| Native call | Previous ns | Current ns | CPU saved |
| --- | ---: | ---: | ---: |
| bind class | 370.0 | 326.8 | 11.68% |
| bind static | 387.6 | 335.5 | 13.44% |
| bind long | 647.2 | 519.3 | 19.76% |
| class | 111.4 | 88.3 | 20.72% |
| static | 125.0 | 103.1 | 17.55% |
| class args | 176.8 | 113.0 | 36.07% |
| static args | 185.3 | 123.1 | 33.55% |
| long class | 447.8 | 372.2 | 16.88% |
| long static | 456.3 | 384.9 | 15.64% |

Binding checks saved 11.68% to 19.76% and rendering saved 15.64% to 36.07% against the previous extension. The [expression benchmark](benchmarks/di-instance-expressions.php) also times the PHP method that calls the extension. The [unshared services benchmark](benchmarks/di-unshared-factories.php) measures the cost of generating full methods and linked service pairs.

```sh
python3 rust/tools/benchmark-json-controller.py --container-instance-expressions --rounds 21 --iterations 1024 --report-only --extension "$SYMFONY_RUST_TEST_EXTENSION"
python3 rust/tools/benchmark-json-controller.py --container-unshared-factories --rounds 21 --iterations 1024 --report-only --extension "$SYMFONY_RUST_TEST_EXTENSION"
```

For the ten expression cases CPU time saved 55.35% to 69.82% against pinned PHP and saved 3.64% to 12.80% against the previous extension across both preload modes. Elapsed time saved 56.44% to 76.44% against pinned PHP without preload. Complete dumps of ordinary services saved 13.45% to 30.30% and nested services saved 10.88% to 16.48% in elapsed time. The twelve unshared service methods saved 19.38% to 49.48%. Complete dumps of unshared pairs saved 17.01% to 22.09% against pinned PHP in elapsed time. Their CPU time ranged from 6.82% slower to 6.41% faster against the previous extension.

Each column uses medians over 21 rounds. The first three columns give CPU time without preload. The elapsed run was separate. The table uses the expression benchmark for the first 22 rows and unshared service pairs for the last four.

| Case | PHP µs | Previous µs | Current µs | CPU saved | CPU saved with preload | Elapsed saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| empty | 0.630 | 0.224 | 0.197 | 68.67% | 68.60% | 76.44% |
| qualified | 0.669 | 0.229 | 0.207 | 69.12% | 69.20% | 71.71% |
| binary | 0.666 | 0.227 | 0.202 | 69.71% | 69.82% | 69.59% |
| named | 1.243 | 0.551 | 0.481 | 61.32% | 61.52% | 62.45% |
| text | 1.016 | 0.438 | 0.414 | 59.31% | 59.95% | 60.59% |
| local | 0.990 | 0.461 | 0.440 | 55.55% | 55.35% | 56.44% |
| nested | 1.779 | 0.612 | 0.546 | 69.28% | 69.13% | 71.66% |
| shared | 2.233 | 0.775 | 0.707 | 68.34% | 68.66% | 72.62% |
| static | 1.285 | 0.517 | 0.498 | 61.24% | 62.15% | 68.09% |
| factory | 1.414 | 0.655 | 0.584 | 58.67% | 58.42% | 62.19% |
| single 1 | 19.098 | 15.727 | 15.773 | 17.41% | 16.75% | 13.45% |
| split 1 | 33.938 | 30.059 | 30.066 | 11.41% | 11.56% | 30.30% |
| single 4 | 54.984 | 47.219 | 47.062 | 14.41% | 19.11% | 19.88% |
| split 4 | 78.234 | 65.609 | 67.594 | 13.60% | 9.40% | 13.76% |
| single 64 | 685.000 | 559.000 | 548.250 | 19.96% | 18.81% | 17.93% |
| split 64 | 769.250 | 644.000 | 638.250 | 17.03% | 17.23% | 14.85% |
| single 256 | 2686.667 | 2253.000 | 2197.333 | 18.21% | 21.30% | 19.67% |
| split 256 | 3034.333 | 2506.000 | 2574.333 | 15.16% | 15.95% | 22.94% |
| nested single 4 | 109.625 | 91.344 | 91.859 | 16.21% | 12.89% | 13.06% |
| nested split 4 | 139.406 | 118.453 | 117.188 | 15.94% | 7.53% | 10.88% |
| nested single 64 | 1372.250 | 1198.000 | 1129.750 | 17.67% | 16.88% | 16.48% |
| nested split 64 | 1479.250 | 1259.500 | 1233.750 | 16.60% | 19.07% | 16.39% |
| pairs single 4 | 71.484 | 58.266 | 58.578 | 18.05% | 17.18% | 22.09% |
| pairs split 4 | 96.109 | 81.312 | 77.844 | 19.01% | 16.53% | 17.01% |
| pairs single 64 | 884.000 | 691.750 | 701.000 | 20.70% | 19.82% | 19.38% |
| pairs split 64 | 1043.500 | 834.500 | 781.000 | 25.16% | 19.08% | 19.15% |

### First dump after changing the expression renderer

A separate PHP-FPM run used one long-lived worker per build. The control contains ordinary public services. The other workload uses the same unshared pairs as the CLI benchmark. Each request compiled a fresh builder, timed the first dump and checked its digest. The table gives median elapsed microseconds over 105 requests per build and case after one warmup.

| Workload | Preload | Service count | Cache | PHP µs | Previous µs | Current µs | Elapsed saved vs PHP |
| --- | --- | ---: | --- | ---: | ---: | ---: | ---: |
| Control | Off | 4 | single | 215.46 | 247.67 | 236.17 | -9.61% |
| Control | Off | 4 | split | 273.04 | 297.83 | 291.04 | -6.59% |
| Control | Off | 64 | single | 891.04 | 802.25 | 799.17 | 10.31% |
| Control | Off | 64 | split | 1005.25 | 908.54 | 926.00 | 7.88% |
| Control | On | 4 | single | 193.08 | 212.67 | 215.71 | -11.72% |
| Control | On | 4 | split | 245.92 | 263.46 | 261.54 | -6.35% |
| Control | On | 64 | single | 879.79 | 786.46 | 789.04 | 10.31% |
| Control | On | 64 | split | 1012.00 | 921.08 | 912.67 | 9.82% |
| Pairs | Off | 4 | single | 231.38 | 264.79 | 262.00 | -13.24% |
| Pairs | Off | 4 | split | 270.92 | 296.54 | 307.42 | -13.47% |
| Pairs | Off | 64 | single | 1080.71 | 926.29 | 930.62 | 13.89% |
| Pairs | Off | 64 | split | 1174.54 | 1045.08 | 1052.96 | 10.35% |
| Pairs | On | 4 | single | 219.54 | 252.33 | 250.71 | -14.20% |
| Pairs | On | 4 | split | 259.04 | 281.17 | 280.29 | -8.20% |
| Pairs | On | 64 | single | 1032.46 | 902.83 | 904.75 | 12.37% |
| Pairs | On | 64 | split | 1160.04 | 1019.12 | 1022.83 | 11.83% |

With unshared pairs, the first dump took 8.20% to 14.20% longer for four services and saved 10.35% to 13.89% for 64 against pinned PHP. The ordinary control took 6.35% to 11.72% longer for four services and saved 7.88% to 10.31% for 64.

For four unshared services the first dump ranged from 3.67% slower to 1.05% faster against the preceding extension. For 64 it took 0.21% to 0.75% longer. The timings for repeated calls include all changes since the pinned PHP revision.

A separate check ran four dumps per PHP-FPM request using one compiled builder and a new dumper for each call. It compared all four artifacts on each of 150 measured requests per configuration. With four services the first call took 5.23% to 16.15% longer on the ordinary workload and took 10.79% to 18.88% longer on the unshared pairs against pinned PHP. The second call saved 4.89% to 9.16% and saved 8.61% to 12.37%, respectively.

The pinned tree uses a dedicated component loader while the candidate normally uses Composer. With equivalent component loaders, the first dump of unshared pairs saved 0.77% to 6.65% against Composer and took 6.93% to 10.72% longer against pinned PHP. The application autoloader is unchanged. The small first dump remains a performance gap.

### Cached application after the renderer change

The storefront ran 21 alternating rounds of 35 batches with 18 requests per batch, Doctrine ORM, SQLite and Twig.
Response digests and persisted data matched the reference. Times are medians in milliseconds per batch.

| Preload | PHP CPU ms | Current CPU ms | PHP elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: |
| Off | 2.068 | 1.946 | 2.301 | 2.563 |
| On | 1.856 | 1.744 | 1.897 | 1.827 |

These requests reuse the compiled container. The comparison measures the whole extension. Engine and scheduling costs affect elapsed time, so these medians do not isolate expression rendering. Full component performance and FrameworkBundle integration remain open.

A second run rotated all three builds on the same host over 21 rounds per preload mode. The CPU columns include user and system time. All times are milliseconds per batch.

| Preload | PHP CPU | Previous CPU | Current CPU | PHP elapsed | Previous elapsed | Current elapsed |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Off | 2.095 | 1.832 | 1.861 | 2.430 | 1.985 | 2.084 |
| On | 2.215 | 2.046 | 2.170 | 2.830 | 2.389 | 2.851 |

Without preload the first run took 11.38% longer than PHP and the second saved 14.22%. With preload the first saved 3.66% and the second took 0.76% longer. The second run also took longer than the previous extension in both modes. The direction changes between runs on this busy host. A consistent application speedup remains unproven.

### First complete container build

A separate PHP-FPM run timed an entire build from constructing a new `ContainerBuilder` through registering the services, compiling and dumping once. The same worker handled each build variant throughout, rotating the request order. After one warmup per case, 63 measurements per build, workload, preload mode, service count and cache layout produced the following medians in microseconds. Each generated cache matched pinned PHP. The CPU columns combine user and system time.

| Workload | Preload | Services | Cache | PHP elapsed | Previous elapsed | Current elapsed | PHP CPU | Previous CPU | Current CPU |
| --- | --- | ---: | --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Control | Off | 4 | single | 2254.1 | 3086.0 | 2446.5 | 1704.0 | 2036.0 | 1942.0 |
| Control | Off | 4 | split | 2559.0 | 2591.4 | 2072.6 | 1799.0 | 1901.0 | 1871.0 |
| Control | Off | 64 | single | 5315.1 | 5289.7 | 4997.3 | 4080.0 | 4047.0 | 3871.0 |
| Control | Off | 64 | split | 6668.8 | 6073.8 | 5817.2 | 4841.0 | 3938.0 | 4343.0 |
| Control | On | 4 | single | 2393.6 | 2147.4 | 2204.9 | 1717.0 | 1671.0 | 1809.0 |
| Control | On | 4 | split | 1826.5 | 1914.7 | 2238.8 | 1637.0 | 1684.0 | 1757.0 |
| Control | On | 64 | single | 5566.0 | 5290.4 | 5534.7 | 4326.0 | 4191.0 | 4213.0 |
| Control | On | 64 | split | 5065.5 | 4719.1 | 4510.0 | 4541.0 | 3952.0 | 4004.0 |
| Pairs | Off | 4 | single | 1718.3 | 1748.7 | 1737.4 | 1610.0 | 1676.0 | 1640.0 |
| Pairs | Off | 4 | split | 1977.1 | 1997.2 | 2056.9 | 1744.0 | 1750.0 | 1860.0 |
| Pairs | Off | 64 | single | 6207.2 | 5993.5 | 6065.6 | 5150.0 | 4734.0 | 4693.0 |
| Pairs | Off | 64 | split | 6712.2 | 6172.4 | 6270.3 | 5612.0 | 4783.0 | 4529.0 |
| Pairs | On | 4 | single | 1903.5 | 1935.5 | 1922.0 | 1738.0 | 1739.0 | 1761.0 |
| Pairs | On | 4 | split | 2016.9 | 2080.2 | 2348.8 | 1755.0 | 1812.0 | 1834.0 |
| Pairs | On | 64 | single | 6289.2 | 5859.8 | 5786.9 | 5076.0 | 4472.0 | 4489.0 |
| Pairs | On | 64 | split | 6765.1 | 5991.8 | 6046.6 | 5215.0 | 4604.0 | 4662.0 |

Against pinned PHP, the complete build with 64 services saved 0.56% to 12.77% in elapsed time and saved 2.61% to 19.30% in CPU time. With four services, elapsed time ranged from 22.58% slower to 19.01% faster and CPU time took 1.32% to 13.97% longer. Optimizing the renderer alone has yet to offset the fixed cost of the smallest containers.

## Unshared factories

For an unshared service the compiled container keeps a factory and invokes it every time the service is requested. The [PHP dumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) selects the factory entry before generating proxy code and finishes the ordinary closure after generating the service body. The [Rust renderer](src/dependency_injection/unshared_factories.rs) emits the public or private key at the first site. It reuses that exact expression twice at the second site. This preserves the original key if setup changes the definition. It indents the body into the output buffer and bounds the complete closure, including both copies of the key, to 1 MiB.

The [bridge](src/zend_bridge.c) reads the current definition and leaves subclasses, custom getters, observers and reflected closures with independent function bindings in PHP. Export and indentation bind separately at their original PHP call sites. PHP handles special and long identifiers and still builds the proxy factory. The [binding check](integration/di-unshared-factories.php) alternates visibility and lazy flags, verifies fallbacks and registers a late override. The [eight tests](tests/UnsharedFactoriesTest.php) also cover proxies, changing the sharing flag and exceptions.

The [controller](integration/di-unshared-factories-controller.php) injects two private services into two public controllers. All four are unshared. The fixture forces a setup failure, checks exception identity, retries and changes each instance before fetching its replacement. The next HTTP request must use the original price. Nine generated files matched pinned PHP byte for byte across both cache layouts. Adding a space after the factory property in an isolated build failed 15 original tests, five additional tests and the controller check. The tests and fixtures from the pinned version stayed unchanged.

### Measuring unshared factories

Run the [benchmark](benchmarks/di-unshared-factories.php) with the extension built for the test PHP.

```sh
python3 rust/tools/benchmark-json-controller.py --container-unshared-factories --rounds 21 --iterations 1024 --report-only --extension "$SYMFONY_RUST_TEST_EXTENSION"
```

The first twelve cases use reflection to generate a complete service method for an unshared object with zero, one or twelve property writes. The next eight time complete dumps of ordinary public services. The final four dump pairs of public pages and private lines. Each case checks the generated source.

The tables show medians from 21 rounds on a busy macOS arm64 host with PHP 8.5.6. User CPU measurements rotate pinned PHP, revision `42c3c71050` and the candidate. The three time columns and a separate elapsed run use OPcache without preload. Positive percentages indicate time saved against pinned PHP. Other builds were running on this host.

| Case | PHP µs | Previous µs | Current µs | CPU saved | CPU saved with preload | Elapsed saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| public | 6.836 | 5.736 | 5.439 | 20.43% | 17.99% | 19.54% |
| private | 6.789 | 5.647 | 5.412 | 20.28% | 17.98% | 19.06% |
| zero | 7.588 | 6.174 | 5.879 | 22.52% | 21.84% | 22.28% |
| numeric | 7.644 | 6.092 | 5.882 | 23.05% | 21.52% | 22.44% |
| leading | 7.659 | 6.058 | 5.856 | 23.54% | 21.80% | 22.71% |
| namespaced | 7.727 | 6.168 | 5.942 | 23.09% | 21.41% | 22.11% |
| quote | 7.613 | 6.040 | 5.851 | 23.15% | 21.55% | 23.05% |
| binary | 7.598 | 6.036 | 5.832 | 23.24% | 21.82% | 22.45% |
| line | 7.631 | 6.067 | 5.867 | 23.11% | 22.13% | 22.86% |
| short | 13.445 | 6.961 | 6.775 | 49.61% | 48.99% | 48.57% |
| medium | 13.861 | 7.210 | 6.963 | 49.77% | 48.92% | 48.57% |
| large | 18.812 | 11.617 | 10.698 | 43.13% | 44.59% | 43.70% |
| single 1 | 18.844 | 15.660 | 15.652 | 16.94% | 17.12% | 16.72% |
| split 1 | 31.129 | 28.602 | 29.555 | 5.06% | 9.04% | 9.00% |
| single 4 | 54.922 | 47.266 | 47.938 | 12.72% | 13.74% | 13.67% |
| split 4 | 74.016 | 65.234 | 64.812 | 12.43% | 12.06% | 11.66% |
| single 64 | 673.250 | 550.250 | 550.750 | 18.20% | 17.92% | 17.93% |
| split 64 | 763.000 | 634.750 | 636.000 | 16.64% | 16.39% | 16.23% |
| single 256 | 2640.333 | 2146.333 | 2153.333 | 18.44% | 18.68% | 18.59% |
| split 256 | 2948.667 | 2435.000 | 2468.667 | 16.28% | 16.27% | 16.10% |
| pairs single 4 | 70.953 | 54.828 | 54.953 | 22.55% | 22.42% | 22.27% |
| pairs split 4 | 91.328 | 76.250 | 77.000 | 15.69% | 17.48% | 17.49% |
| pairs single 64 | 874.750 | 695.250 | 692.750 | 20.81% | 20.34% | 20.06% |
| pairs split 64 | 950.000 | 786.250 | 771.750 | 18.76% | 19.16% | 19.07% |

### First PHP-FPM dump with unshared factories

A separate PHP-FPM run used one long-lived worker per build. The control contains ordinary public services. The other workload uses the same unshared pairs as the CLI benchmark. Each request compiled a fresh builder, timed the first dump and checked its digest. The table gives median elapsed microseconds over 105 requests per build and case after one warmup.

| Workload | Preload | Service count | Cache | PHP µs | Previous µs | Current µs | Elapsed saved vs PHP |
| --- | --- | ---: | --- | ---: | ---: | ---: | ---: |
| Control | Off | 4 | single | 170.04 | 190.38 | 190.42 | -11.98% |
| Control | Off | 4 | split | 214.46 | 222.62 | 226.46 | -5.60% |
| Control | Off | 64 | single | 814.50 | 725.79 | 726.33 | 10.82% |
| Control | Off | 64 | split | 926.62 | 821.83 | 820.08 | 11.50% |
| Control | On | 4 | single | 155.71 | 177.21 | 173.67 | -11.53% |
| Control | On | 4 | split | 193.38 | 210.96 | 207.29 | -7.20% |
| Control | On | 64 | single | 799.88 | 709.21 | 704.46 | 11.93% |
| Control | On | 64 | split | 909.04 | 810.00 | 803.29 | 11.63% |
| Pairs | Off | 4 | single | 181.83 | 202.21 | 203.00 | -11.64% |
| Pairs | Off | 4 | split | 232.50 | 253.00 | 254.33 | -9.39% |
| Pairs | Off | 64 | single | 1003.62 | 875.83 | 866.04 | 13.71% |
| Pairs | Off | 64 | split | 1113.42 | 964.54 | 958.33 | 13.93% |
| Pairs | On | 4 | single | 175.25 | 195.38 | 197.79 | -12.86% |
| Pairs | On | 4 | split | 212.29 | 226.46 | 227.71 | -7.26% |
| Pairs | On | 64 | single | 995.33 | 865.42 | 857.67 | 13.83% |
| Pairs | On | 64 | split | 1109.50 | 964.38 | 963.29 | 13.18% |

With unshared pairs, the first dump took 7.26% to 12.86% longer for four services and saved 13.18% to 13.93% for 64 against pinned PHP. The ordinary control took 5.60% to 11.98% longer for four services and saved 10.82% to 11.93% for 64.

The twelve complete service methods saved 17.98% to 49.77% in CPU time against PHP and saved 1.78% to 9.02% against the preceding revision. Repeated generation of whole containers with unshared services saved 15.69% to 22.55% against PHP and ranged from 0.98% slower to 1.85% faster against the preceding revision in CPU time. Elapsed time for the same complete containers saved 17.49% to 22.27% against PHP.

For four unshared services the first dump took 0.39% to 1.24% longer against the preceding extension. For 64 it saved 0.11% to 1.12%. The timings for repeated calls include all changes since the pinned PHP revision.

A separate check ran four dumps per PHP-FPM request using one compiled builder and a new dumper for each call. It compared all four artifacts on each of 150 measured requests per configuration. With four services the first call took 4.94% to 14.20% longer on the ordinary workload and took 2.20% to 19.63% longer on the unshared pairs against pinned PHP. The second call saved 7.00% to 7.99% and saved 9.26% to 12.04%, respectively.

The pinned tree uses a dedicated component loader while the candidate normally uses Composer. With equivalent component loaders, the first dump of unshared pairs ranged from 0.03% slower to 6.55% faster against Composer and took 5.86% to 11.52% longer against pinned PHP. The application autoloader is unchanged. The small first dump remains a performance gap.

### Cached application after unshared factory changes

The storefront ran 21 alternating rounds of 35 batches with 18 requests per batch, Doctrine ORM, SQLite and Twig.
Response digests and persisted data matched the reference. Times are medians in milliseconds per batch.

| Preload | PHP CPU ms | Current CPU ms | PHP elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: |
| Off | 1.553 | 1.371 | 1.551 | 1.370 |
| On | 1.579 | 1.394 | 1.579 | 1.392 |

These requests reuse the compiled container. The comparison measures the whole extension. Engine and scheduling costs affect elapsed time, so these medians do not isolate the unshared factories. Full component performance and FrameworkBundle integration remain open.

## Service accessors

The [PHP dumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) asks for the expression that reads a service from a compiled container. The [bridge](src/zend_bridge.c) looks up the current definition on every call, including numeric keys. The [Rust renderer](src/dependency_injection/service_accessors.rs) selects the public or private array and quotes the identifier. For a service shared before setup finishes, it also indents the setup code and writes a catch block that removes the same entry and rethrows the original exception. Both paths use one output buffer.

The first eligible call at each site runs PHP to bind the built-in functions used by the original exporter and indentation code. The site switches to Rust only after a successful call. Missing definitions, subclasses, custom functions, reflected closures with independent bindings, identifiers containing a line feed or NUL, identifiers over 4096 bytes and blocks exceeding 1 MiB retain the PHP implementation.

The [binding check](integration/di-service-accessors.php) changes visibility repeatedly and registers a late override. The [controller](integration/di-service-accessors-controller.php) forces a failure in a private cycle. It checks that the original exception escapes, both partial services disappear and the next request can retry before the container resets. Nine generated files across both layouts matched pinned PHP byte for byte. Adding an extra space inside a private key in an isolated build failed six original tests, four of the [new tests](tests/ServiceAccessorsTest.php) and the controller check. All original tests and fixtures stayed unchanged.

### Measuring service accessors

Run the [benchmark](benchmarks/di-service-accessors.php) with the extension built for the test PHP.

```sh
python3 rust/tools/benchmark-json-controller.py --container-service-accessors --rounds 21 --iterations 1024 --report-only --extension "$SYMFONY_RUST_TEST_EXTENSION"
```

The first twelve cases call the original private method through reflection with public and private definitions. The next eight time complete dumps of ordinary public services. The final four dump linked pairs with two replacements each and a cleanup guard. Each case checks the generated source.

The tables show medians from 21 rounds on a busy macOS arm64 host with PHP 8.5.6. User CPU measurements rotate pinned PHP, revision `8c85ce462a` and the candidate. The three time columns and a separate elapsed run use OPcache without preload. Positive percentages indicate time saved against pinned PHP. Other builds were running on this host.

| Case | PHP µs | Previous µs | Current µs | CPU saved | CPU saved with preload | Elapsed saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| public | 0.242 | 0.233 | 0.127 | 47.50% | 48.63% | 50.28% |
| private | 0.246 | 0.237 | 0.129 | 47.54% | 48.11% | 47.24% |
| zero | 0.229 | 0.219 | 0.121 | 47.28% | 47.74% | 49.01% |
| numeric | 0.246 | 0.235 | 0.128 | 48.04% | 49.11% | 47.71% |
| leading | 0.242 | 0.233 | 0.124 | 48.79% | 49.70% | 49.53% |
| namespaced | 0.259 | 0.253 | 0.142 | 45.03% | 45.08% | 45.07% |
| quote | 0.245 | 0.239 | 0.131 | 46.53% | 47.34% | 46.46% |
| binary | 0.239 | 0.233 | 0.124 | 48.34% | 48.31% | 48.62% |
| empty | 0.222 | 0.214 | 0.116 | 48.00% | 48.72% | 48.86% |
| short | 0.272 | 0.266 | 0.145 | 46.61% | 46.46% | 49.79% |
| medium | 0.387 | 0.367 | 0.219 | 43.38% | 42.31% | 46.33% |
| large | 2.669 | 2.719 | 1.675 | 37.26% | 39.42% | 40.41% |
| single 1 | 20.051 | 16.754 | 18.461 | 7.93% | 6.76% | 25.12% |
| split 1 | 33.965 | 31.449 | 32.430 | 4.52% | 1.24% | 11.28% |
| single 4 | 55.219 | 50.062 | 52.109 | 5.63% | 12.86% | 15.93% |
| split 4 | 78.453 | 67.250 | 80.078 | -2.07% | 16.79% | 6.82% |
| single 64 | 682.250 | 623.250 | 595.750 | 12.68% | 18.14% | 19.87% |
| split 64 | 765.500 | 663.000 | 668.750 | 12.64% | 16.56% | 20.55% |
| single 256 | 2683.667 | 2222.333 | 2383.333 | 11.19% | 20.75% | 30.59% |
| split 256 | 3031.000 | 2529.333 | 2794.333 | 7.81% | 14.66% | 17.68% |
| pairs single 4 | 102.516 | 67.094 | 71.656 | 30.10% | 28.22% | 25.40% |
| pairs split 4 | 125.609 | 91.688 | 90.594 | 27.88% | 21.04% | 26.13% |
| pairs single 64 | 1318.000 | 986.500 | 900.250 | 31.70% | 26.92% | 25.08% |
| pairs split 64 | 1358.750 | 1041.000 | 1003.000 | 26.18% | 23.13% | 29.42% |

### First PHP-FPM dump with service accessors

A separate PHP-FPM run used one long-lived worker per build. The control contains ordinary public services. The other workload uses the same linked pairs as the CLI benchmark. Each request compiled a fresh builder, timed the first dump and checked its digest. The table gives median elapsed microseconds over 105 requests per build and case after one warmup.

| Workload | Preload | Service count | Cache | PHP µs | Previous µs | Current µs | Elapsed saved vs PHP |
| --- | --- | ---: | --- | ---: | ---: | ---: | ---: |
| Control | Off | 4 | single | 213.75 | 240.71 | 239.00 | -11.81% |
| Control | Off | 4 | split | 268.50 | 295.08 | 287.12 | -6.94% |
| Control | Off | 64 | single | 961.96 | 861.17 | 823.38 | 14.41% |
| Control | Off | 64 | split | 1077.75 | 967.79 | 971.29 | 9.88% |
| Control | On | 4 | single | 203.96 | 234.21 | 239.29 | -17.32% |
| Control | On | 4 | split | 254.33 | 278.58 | 275.96 | -8.50% |
| Control | On | 64 | single | 920.04 | 849.58 | 843.33 | 8.34% |
| Control | On | 64 | split | 1058.92 | 959.75 | 954.75 | 9.84% |
| Pairs | Off | 4 | single | 225.58 | 246.42 | 246.83 | -9.42% |
| Pairs | Off | 4 | split | 273.50 | 283.71 | 283.33 | -3.60% |
| Pairs | Off | 64 | single | 1406.96 | 1131.08 | 1119.67 | 20.42% |
| Pairs | Off | 64 | split | 1548.00 | 1258.00 | 1233.83 | 20.29% |
| Pairs | On | 4 | single | 220.46 | 233.25 | 237.96 | -7.94% |
| Pairs | On | 4 | split | 262.88 | 271.54 | 268.04 | -1.97% |
| Pairs | On | 64 | single | 1402.58 | 1144.38 | 1124.75 | 19.81% |
| Pairs | On | 64 | split | 1550.67 | 1269.62 | 1252.54 | 19.23% |

With circular pairs, the first dump took 1.97% to 9.42% longer for four services and saved 19.23% to 20.42% for 64 against pinned PHP. The ordinary control took 6.94% to 17.32% longer for four services and saved 8.34% to 14.41% for 64.

The twelve accessor cases saved 37.26% to 49.70% in CPU time against PHP and saved 38.41% to 47.46% against the preceding revision. Repeated generation of whole containers with cycles saved 21.04% to 31.70% against PHP and ranged from 6.80% slower to 8.74% faster against the preceding revision in CPU time. Elapsed time for the same complete containers saved 25.08% to 29.42% against PHP.

The ordinary four-service split case used 2.07% more CPU than pinned PHP in the first run without preload. A repeat with one persistent CLI process per build, rotating their order for 45 measured rounds after warmup, saved 11.56% CPU without preload and 11.98% with preload. Elapsed time fell by 11.94% and 13.21%, respectively. These repeated runs do not measure the first dump of a request.

A separate check ran four dumps per PHP-FPM request using one compiled builder and a new dumper for each call. It compared all four artifacts on each of 150 measured requests per configuration. With four services the first call took 6.54% to 16.96% longer on the ordinary workload and took 3.66% to 8.73% longer on the linked pairs against pinned PHP. The second call saved 5.28% to 7.34% and saved 16.28% to 21.48%, respectively.

The pinned tree uses a dedicated component loader while the candidate normally uses Composer. Giving the candidate an equivalent component loader reduced its first-call time on linked pairs. That first dump saved 0.93% to 5.26% against Composer and took 2.42% to 5.36% longer against pinned PHP. The application autoloader is unchanged. The small first dump remains a performance gap.

### Cached application after service accessor changes

The storefront ran 21 alternating rounds of 35 batches with 18 requests per batch, Doctrine ORM, SQLite and Twig.
Response digests and persisted data matched the reference. Times are medians in milliseconds per batch.

| Preload | PHP CPU ms | Current CPU ms | PHP elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: |
| Off | 1.958 | 1.756 | 2.085 | 1.896 |
| On | 2.047 | 1.878 | 2.349 | 2.079 |

These requests reuse the compiled container. The comparison measures the whole extension. Engine and scheduling costs affect elapsed time, so these medians do not isolate the service accessors. Full component performance and FrameworkBundle integration remain open.

## Function checks during service generation

The [Rust check](src/dependency_injection/dumper_builtins.rs) combines the functions needed to render a class, its arguments and a method call. A class and a text argument both use `preg_match` and `str_replace`. A service slot and an explicit reference can both require `str_contains` and `sprintf`. Each distinct name is looked up once per check. The result lives only for that call, so the next one can detect a function defined in the meantime. PHP keeps separate binding flags at the original call sites.

The Rust tests cover all 256 combinations of the eight flags. They verify the exact namespaces, detect duplicate lookups and simulate a late override. Dropping the method check for `implode` in an isolated build failed the combination test. A separate PHP comparison exercised twelve overrides, one per process, with 1,034 results per override. All 12,408 results matched revision `c677d36b22` on PHP 8.5.6 and a debug build of PHP 8.5.14 with OPcache off, on, preloaded, JIT and preloaded JIT.

The following medians use 41 alternating rounds of 32,768 calls on a busy macOS arm64 host with PHP 8.5.6. The four checks saved 5.56% to 14.56% in user CPU time against the previous extension. The last row renders an already bound call without checking any new function names.

| Operation | Previous CPU ns | Current CPU ns | CPU saved |
| --- | ---: | ---: | ---: |
| Constructor | 494 | 422 | 14.56% |
| Static factory | 503 | 445 | 11.62% |
| Wither with a nested array and service reference | 1139 | 997 | 12.46% |
| Wither with integers | 501 | 473 | 5.56% |
| Already bound method calls | 800 | 784 | 2.04% |

The unchanged [circular services](benchmarks/di-circular-services.php) and [service setup](benchmarks/di-service-setup.php) benchmarks also exercise the code after binding. The twelve circular call cases and four setup method cases saved 8.19% to 77.27% in elapsed time against pinned PHP. Generating complete containers with linked pairs saved 19.58% to 26.75%. These elapsed comparisons use 11 rounds with 1,024 iterations. In 15 rounds of CPU measurements with and without preload, the method cases ranged from 5.36% slower to 6.73% faster against the previous extension.

A reused PHP-FPM worker compiled a fresh builder for each of 105 requests per case, then timed the first dump in each request. With linked pairs the first dump took 2.38% to 8.31% longer for four services and saved 18.24% to 19.85% for 64 against pinned PHP. The ordinary control took 8.98% to 14.09% longer and saved 9.21% to 10.15%, respectively. Against the previous extension the four linked services ranged from 2.47% slower to 0.78% faster. The first dump of a small container remains an open performance issue.

## Service blocks

The [PHP dumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) indents generated code in four places. These cover a proxy include, cleanup on failed setup, creation of an unshared service and a conditional statement. The [Rust renderer](src/dependency_injection/service_blocks.rs) scans for line feeds and writes a byte buffer directly. It preserves the trailing newline, binary strings, carriage returns and the two lines PHP considers false, an empty line and a single `0`. PHP handles input or output beyond 1 MiB and allocation failures.

Each site first calls PHP to establish the namespace bindings for `explode`, `array_map` and `implode`. The helper returns false to request this step and null to retain the original path. Only a successful PHP call with the built-in functions enables that site's native path. A closure obtained through reflection can have a separate function cache even when it shares the static flag. The [bridge](src/zend_bridge.c) keeps both indentation and the preceding condition in PHP for these closures. The [integration check](integration/di-service-blocks.php) loads the dumper through Composer, registers an override after the first closure call and then compares the old closure, a fresh closure and ordinary invocation. This caught a difference on PHP 8.5.6 with the tracing JIT.

The [controller fixture](integration/di-service-blocks-controller.php) exercises two cycles, an optional tenant, a failed setup followed by a retry and an unshared service. Nine generated files matched pinned PHP byte for byte with and without the extension on both PHP builds and both preload settings. Removing one indentation space in an isolated build failed 16 original tests, seven of the [eight new tests](tests/ServiceBlocksTest.php) and the controller check. All original tests and fixtures stayed unchanged.

### Measuring service blocks

Run the [benchmark](benchmarks/di-service-blocks.php) with the extension built for the test PHP.

```sh
python3 rust/tools/benchmark-json-controller.py --container-service-blocks --rounds 21 --iterations 1024 --report-only --extension "$SYMFONY_RUST_TEST_EXTENSION"
```

The first twelve cases invoke the original conditional wrapper on one optional reference. They include the cost of the condition and reflection. The next eight time complete dumps of ordinary public services. The final four dump linked pairs with two replacements each and a cleanup guard. All workloads check the generated source.

The tables show medians from 21 rounds on a busy macOS arm64 host with PHP 8.5.6. User CPU measurements rotate pinned PHP, revision `6e015ab82e` and the candidate. The three time columns and a separate elapsed run use OPcache without preload. Positive percentages indicate time saved against pinned PHP. Other builds were running on this host.

| Case | PHP µs | Previous µs | Current µs | CPU saved | CPU saved with preload | Elapsed saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| empty | 0.911 | 0.448 | 0.370 | 59.35% | 59.76% | 59.01% |
| zero | 0.952 | 0.454 | 0.376 | 60.49% | 59.27% | 58.74% |
| plain | 0.924 | 0.474 | 0.365 | 60.48% | 60.27% | 60.40% |
| blank | 1.016 | 0.549 | 0.388 | 61.83% | 63.68% | 61.98% |
| binary | 1.046 | 0.579 | 0.379 | 63.77% | 62.67% | 62.21% |
| return | 1.003 | 0.538 | 0.398 | 60.34% | 62.61% | 61.19% |
| two | 1.152 | 0.620 | 0.388 | 66.33% | 62.47% | 62.08% |
| four | 1.246 | 0.755 | 0.436 | 65.04% | 64.58% | 64.43% |
| eight | 1.546 | 1.032 | 0.489 | 68.37% | 67.29% | 67.06% |
| mixed | 2.208 | 1.742 | 0.652 | 70.45% | 69.61% | 69.35% |
| medium | 3.152 | 2.603 | 0.914 | 71.01% | 70.95% | 70.78% |
| large | 18.597 | 18.641 | 4.341 | 76.66% | 76.48% | 77.86% |
| single 1 | 22.445 | 19.352 | 19.469 | 13.26% | 17.47% | 17.15% |
| split 1 | 39.785 | 38.254 | 37.656 | 5.35% | 8.52% | 8.87% |
| single 4 | 62.203 | 63.484 | 54.266 | 12.76% | 14.16% | 13.38% |
| split 4 | 92.500 | 78.250 | 85.375 | 7.70% | 12.28% | 12.18% |
| single 64 | 798.000 | 640.500 | 659.250 | 17.39% | 17.91% | 17.03% |
| split 64 | 900.500 | 742.500 | 786.250 | 12.69% | 19.93% | 16.02% |
| single 256 | 3131.333 | 2789.000 | 2517.667 | 19.60% | 17.78% | 18.38% |
| split 256 | 3566.333 | 3215.000 | 3021.667 | 15.27% | 14.38% | 16.02% |
| pairs single 4 | 109.922 | 83.562 | 75.688 | 31.14% | 26.22% | 26.59% |
| pairs split 4 | 128.344 | 117.188 | 114.969 | 10.42% | 22.62% | 23.33% |
| pairs single 64 | 1542.250 | 1209.750 | 1040.000 | 32.57% | 26.54% | 25.00% |
| pairs split 64 | 1652.000 | 1315.000 | 1258.000 | 23.85% | 28.11% | 24.02% |

### First PHP-FPM dump with service blocks

A separate PHP-FPM run used one long-lived worker per build. The control contains ordinary public services. The other workload uses the same linked pairs as the CLI benchmark. Each request compiled a fresh builder, timed the first dump and checked its digest. The table gives median elapsed microseconds over 105 requests per build and case after one warmup.

| Workload | Preload | Service count | Cache | PHP µs | Previous µs | Current µs | Elapsed saved vs PHP |
| --- | --- | ---: | --- | ---: | ---: | ---: | ---: |
| Control | Off | 4 | single | 195.08 | 212.58 | 207.83 | -6.54% |
| Control | Off | 4 | split | 240.46 | 252.54 | 249.54 | -3.78% |
| Control | Off | 64 | single | 925.79 | 831.04 | 825.83 | 10.80% |
| Control | Off | 64 | split | 1049.79 | 937.33 | 936.25 | 10.82% |
| Control | On | 4 | single | 174.04 | 198.79 | 200.96 | -15.47% |
| Control | On | 4 | split | 225.71 | 246.92 | 250.08 | -10.80% |
| Control | On | 64 | single | 915.62 | 816.21 | 823.29 | 10.08% |
| Control | On | 64 | split | 1026.00 | 942.92 | 937.96 | 8.58% |
| Pairs | Off | 4 | single | 257.04 | 267.50 | 269.29 | -4.77% |
| Pairs | Off | 4 | split | 296.83 | 312.75 | 313.25 | -5.53% |
| Pairs | Off | 64 | single | 1453.88 | 1207.92 | 1172.42 | 19.36% |
| Pairs | Off | 64 | split | 1701.04 | 1455.46 | 1364.42 | 19.79% |
| Pairs | On | 4 | single | 240.21 | 266.88 | 263.46 | -9.68% |
| Pairs | On | 4 | split | 294.33 | 307.38 | 304.38 | -3.41% |
| Pairs | On | 64 | single | 1505.54 | 1268.83 | 1200.67 | 20.25% |
| Pairs | On | 64 | split | 1702.75 | 1411.33 | 1371.29 | 19.47% |

With circular pairs, the first dump took 3.41% to 9.68% longer for four services and saved 19.36% to 20.25% for 64 against pinned PHP. The ordinary control took 3.78% to 15.47% longer for four services and saved 8.58% to 10.82% for 64.

The twelve block cases saved 59.27% to 76.66% in CPU time against PHP and saved 17.25% to 76.71% against the preceding revision. Repeated generation of whole containers with cycles saved 10.42% to 32.57% against PHP and saved 1.89% to 14.03% against the preceding revision in CPU time. Elapsed time for the same complete containers saved 23.33% to 26.59% against PHP.

A separate check ran four dumps per PHP-FPM request using one compiled builder and a new dumper for each call. It compared all four artifacts on each of 150 measured requests per configuration. With four services the first call took 6.95% to 14.81% longer on the ordinary workload and took 2.82% to 7.93% longer on the linked pairs against pinned PHP. The second call saved 6.45% to 8.33% and saved 16.23% to 20.09%, respectively.

The pinned tree uses a dedicated component loader while the candidate normally uses Composer. Giving the candidate an equivalent component loader reduced its first-call time on linked pairs. That first dump saved 0.71% to 3.12% against Composer and still took 0.90% to 3.40% longer against pinned PHP. The application autoloader is unchanged. The small first dump remains a performance gap.

### Cached application after service block changes

The storefront ran 21 alternating rounds of 35 batches with 18 requests per batch, Doctrine ORM, SQLite and Twig.
Response digests and persisted data matched the reference. Times are medians in milliseconds per batch.

| Preload | PHP CPU ms | Current CPU ms | PHP elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: |
| Off | 1.811 | 1.708 | 1.905 | 1.751 |
| On | 1.822 | 1.655 | 1.824 | 1.676 |

These requests reuse the compiled container. The comparison measures the whole extension. Engine and scheduling costs affect elapsed time, so these medians do not isolate indentation. Full component performance and FrameworkBundle integration remain open.

## Method calls through reflection

PHP can share static variables between two closures made with `ReflectionMethod::getClosure()` while resolving unqualified function names independently. A late definition of `Symfony\Component\DependencyInjection\Dumper\implode` must leave the first closure’s binding alone. A fresh closure or the ordinary method may see the new definition.

The extension now checks the calling frame before reusing method binding flags. Reflected method closures take the original PHP path for setters and withers. The ordinary dumper still renders eligible batches in Rust. Both [service setup](benchmarks/di-service-setup.php) and [circular service](benchmarks/di-circular-services.php) benchmarks use `ReflectionMethod::invoke()` to time this ordinary path. Their input cases, output comparisons and direct native checks are unchanged. Earlier timing tables used closures and describe the revisions tested at that time.

The [late binding check](integration/di-method-bindings.php) failed on `b6a7142b97` and passed with the fix in all ten release and debug PHP configurations. The checks include OPcache off, OPcache on, preload, JIT and JIT with preload. Six differences across fourteen sequences of closure creation and late function definition disappeared. Additional comparisons mixed two closures and direct calls across 9,600 inputs, 24 JIT configurations and 19,200 cases per PHP-FPM worker.

### Method binding measurements

The table covers the twelve circular method cases, four complete dumps with linked pairs and the four ordinary method cases. CPU figures use 15 rotating rounds of pinned PHP, `b6a7142b97` and this revision. The first three numeric columns show median user CPU time in microseconds without preload. Elapsed figures use 11 alternating rounds against pinned PHP. Both scripts used 1,024 iterations on macOS arm64 with PHP 8.5.6. Positive percentages indicate time saved against pinned PHP.

| Case | PHP µs | Previous µs | Current µs | CPU saved | CPU saved with preload | Elapsed saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| loop setter | 0.454 | 0.379 | 0.376 | 17.14% | -1.15% | 17.37% |
| loop public | 0.860 | 0.450 | 0.456 | 46.98% | 29.92% | 37.43% |
| loop private | 0.714 | 0.448 | 0.454 | 36.35% | 38.81% | 53.39% |
| loop quote | 0.749 | 0.451 | 0.457 | 39.02% | 39.01% | 44.50% |
| loop named | 1.177 | 0.476 | 0.481 | 59.17% | 57.65% | 62.32% |
| loop shared | 1.472 | 0.699 | 0.703 | 52.28% | 49.29% | 55.73% |
| loop typed | 1.738 | 0.724 | 0.765 | 55.99% | 57.78% | 64.85% |
| loop values | 1.941 | 0.492 | 0.532 | 72.61% | 74.73% | 74.59% |
| loop nested | 2.707 | 0.636 | 0.648 | 76.05% | 74.69% | 77.27% |
| loop twice | 1.843 | 0.590 | 0.609 | 66.94% | 64.85% | 76.48% |
| loop next | 0.968 | 0.479 | 0.486 | 49.84% | 46.20% | 55.18% |
| loop cycle | 3.202 | 0.892 | 0.907 | 71.67% | 70.92% | 78.17% |
| loop pairs single 4 | 109.953 | 78.109 | 80.984 | 26.35% | 25.50% | 28.96% |
| loop pairs split 4 | 132.406 | 102.172 | 109.906 | 16.99% | 26.72% | 29.10% |
| loop pairs single 64 | 1403.750 | 1060.250 | 1077.000 | 23.28% | 23.31% | 33.73% |
| loop pairs split 64 | 1512.250 | 1193.000 | 1226.250 | 18.91% | 24.72% | 0.01% |
| init setter | 0.821 | 0.339 | 0.348 | 57.64% | 56.51% | 58.79% |
| init wither | 1.454 | 0.460 | 0.473 | 67.46% | 66.25% | 65.67% |
| init calls | 1.199 | 0.399 | 0.402 | 66.44% | 64.37% | 64.53% |
| init inject | 2.972 | 0.661 | 0.724 | 75.63% | 78.51% | 77.33% |

The host was busy. In the circular benchmark the ordinary four-service split control took 41.99% longer in elapsed time. The same control in the setup benchmark was faster. The preloaded single setter also showed a small CPU regression in the first run. A follow-up used 2,048 iterations per round for these two cases. The first series used fresh CLI processes over 21 rounds. The second used one process per build over 45 rounds after a warmup. Each round rotated all three builds. Each percentage below compares the median with pinned PHP.

| Process | Preload | Setter CPU saved | Setter elapsed saved | Split CPU saved | Split elapsed saved |
| --- | --- | ---: | ---: | ---: | ---: |
| Fresh CLI | Off | 10.43% | 10.36% | 12.21% | 11.23% |
| Fresh CLI | On | -4.34% | -24.96% | -1.15% | -12.43% |
| Reused CLI | Off | 11.08% | 12.06% | 8.07% | 6.78% |
| Reused CLI | On | 10.32% | 8.46% | 7.14% | 6.23% |

The reused processes showed gains on both workloads in both modes. Fresh processes remained inconsistent with preload. These results do not establish a first-load speedup.

## Circular services

Two controllers can form a cycle through a collaborator. When setup replaces an instance, a later lookup must see its last replacement. When setup throws, the container must forget any instance it already exposed.

For a shared non-lazy service, [PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) passes the current definition, service ID and calls to the [Rust adapter](src/dependency_injection.rs). The [publication rule](src/dependency_injection/circular_services.rs) finds the last wither by scanning backwards. The forward pass validates and emits all calls in order. Earlier withers only replace the local instance. The last also assigns the correct public or private slot. A batch of ordinary setters leaves the existing publication state alone.

Rust returns both the statements and a flag after successful rendering. PHP uses the flag to keep the original cleanup on failure. If a namespace function still needs to bind, the first pass uses PHP before recording that binding. Optional setters, overridden getters, unsupported values and IDs requiring special export use PHP. No PHP service object is cached in the extension.

### Circular service checks

- [Eight tests](tests/CircularServicesTest.php) cover ordering, public and private slots, changed IDs, optional setters, local variables, getter order, exceptions and multiline IDs. The [direct check](integration/di-circular-services.php) changes visibility and ID 512 times, verifies the returned code and flag, and checks that the definition can be collected.
- The [controller check](integration/di-circular-services-controller.php) exercises two service cycles in single and split caches. Two withers each return a clone. The collaborator fails after seeing the published page. Both services must disappear before a successful retry. Each of ten resets checks the collaborator’s identity, the latest revision and the tenant for two requests.
- All eight generated files matched across pinned PHP, the fallback and the extension in both preload modes on release and debug PHP. An isolated build emitted an incorrect assignment. All 2,247 original DI cases still matched. Two new tests and the generated controller check detected the change in both preload modes.

Both preload modes matched 783 Config cases, 2,247 DI cases, 2,806 HttpKernel cases and 557 lifecycle cases. The 8,825 protected files stayed unchanged. Comparisons covered 9,600 generated inputs, twelve namespace override sequences, 24 JIT configurations and 19,200 cases per PHP-FPM worker with 24 collection checks. The 364 Rust tests, formatting, Clippy, rustdoc and dependency checks passed. PHPStan reported 22 diagnostics on PhpDumper, unchanged from the preceding revision and one fewer than pinned PHP.

### Circular service measurements

After building the release extension, run the [benchmark](benchmarks/di-circular-services.php) with

```sh
python3 rust/tools/benchmark-json-controller.py --container-circular-services --rounds 21 --iterations 1024 --extension rust/target/release/libsymfony_rust.dylib
```

The first twelve cases measure method generation after three warmups. The benchmark checks the exact PHP statements and verifies the native flag. The next eight are controls with ordinary public services. The last four generate complete containers with pairs of mutually dependent services, two withers per service and a setter linking the pair. The benchmark counts assignments to the final instance and checks cleanup for every service.

Values are medians across 21 rounds on a busy macOS arm64 host running PHP 8.5.6. Other builds were active during sampling. Prefer CPU measurements for this comparison. The user CPU runs rotate pinned PHP, revision `eeead4cd71` and this build. The first three numeric columns omit preload. The elapsed column uses a separate run against pinned PHP without preload. Positive percentages indicate time saved against pinned PHP.

| Case | PHP µs | Previous µs | Current µs | CPU saved | CPU saved with preload | Elapsed saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| setter | 0.341 | 0.380 | 0.294 | 13.61% | 13.87% | 14.03% |
| public | 0.607 | 0.643 | 0.365 | 39.89% | 39.77% | 40.16% |
| private | 0.608 | 0.639 | 0.364 | 40.06% | 39.51% | 40.39% |
| quote | 0.604 | 0.644 | 0.365 | 39.52% | 39.13% | 39.58% |
| named | 1.045 | 0.856 | 0.382 | 63.43% | 62.85% | 63.30% |
| shared | 1.379 | 0.785 | 0.602 | 56.39% | 56.11% | 56.26% |
| typed | 1.625 | 1.070 | 0.632 | 61.10% | 60.85% | 61.44% |
| values | 1.830 | 0.927 | 0.405 | 77.85% | 77.76% | 77.36% |
| nested | 2.528 | 1.004 | 0.537 | 78.75% | 78.57% | 78.21% |
| twice | 1.729 | 1.328 | 0.501 | 71.02% | 70.98% | 70.71% |
| next | 0.873 | 0.913 | 0.393 | 54.99% | 55.25% | 54.95% |
| cycle | 3.073 | 2.039 | 0.799 | 73.99% | 74.04% | 74.06% |
| single 1 | 21.242 | 18.035 | 17.992 | 15.30% | 16.96% | 15.97% |
| split 1 | 34.617 | 32.305 | 32.516 | 6.07% | 8.89% | 8.48% |
| single 4 | 61.703 | 53.859 | 53.781 | 12.84% | 13.50% | 13.34% |
| split 4 | 83.344 | 73.844 | 73.359 | 11.98% | 12.47% | 12.14% |
| single 64 | 760.250 | 632.500 | 631.250 | 16.97% | 17.30% | 17.09% |
| split 64 | 854.500 | 724.000 | 731.250 | 14.42% | 15.89% | 15.71% |
| single 256 | 2982.667 | 2488.333 | 2492.000 | 16.45% | 16.61% | 18.64% |
| split 256 | 3346.667 | 2842.000 | 2843.000 | 15.05% | 15.93% | 17.10% |
| pairs single 4 | 102.812 | 84.219 | 77.562 | 24.56% | 24.14% | 24.87% |
| pairs split 4 | 127.328 | 108.812 | 100.797 | 20.84% | 21.21% | 20.34% |
| pairs single 64 | 1372.250 | 1148.250 | 1075.000 | 21.66% | 23.67% | 22.85% |
| pairs split 64 | 1482.750 | 1259.000 | 1180.000 | 20.42% | 22.65% | 22.05% |

### First PHP-FPM dump with circular services

A separate PHP-FPM run used one long-lived worker per build. The control contains ordinary public services. The other workload uses the same linked pairs as the CLI benchmark. Each request compiled a fresh builder, timed the first dump and checked its digest. The table gives median elapsed microseconds over 105 requests per build and case after one warmup.

| Workload | Preload | Service count | Cache | PHP µs | Previous µs | Current µs | Elapsed saved vs PHP |
| --- | --- | ---: | --- | ---: | ---: | ---: | ---: |
| Control | Off | 4 | single | 223.04 | 261.33 | 260.12 | -16.63% |
| Control | Off | 4 | split | 280.88 | 299.54 | 296.96 | -5.73% |
| Control | Off | 64 | single | 1079.75 | 957.79 | 961.58 | 10.94% |
| Control | Off | 64 | split | 1251.42 | 1110.58 | 1099.17 | 12.17% |
| Control | On | 4 | single | 212.12 | 253.79 | 250.38 | -18.03% |
| Control | On | 4 | split | 279.79 | 298.92 | 297.04 | -6.17% |
| Control | On | 64 | single | 1031.12 | 884.50 | 896.71 | 13.04% |
| Control | On | 64 | split | 1205.33 | 1144.08 | 1069.92 | 11.23% |
| Pairs | Off | 4 | single | 272.83 | 294.75 | 297.54 | -9.06% |
| Pairs | Off | 4 | split | 335.00 | 344.33 | 348.50 | -4.03% |
| Pairs | Off | 64 | single | 1961.96 | 1577.88 | 1591.62 | 18.88% |
| Pairs | Off | 64 | split | 2022.96 | 1903.33 | 1665.21 | 17.68% |
| Pairs | On | 4 | single | 267.75 | 301.67 | 290.88 | -8.64% |
| Pairs | On | 4 | split | 315.50 | 343.71 | 338.04 | -7.14% |
| Pairs | On | 64 | single | 1986.88 | 1635.42 | 1573.12 | 20.82% |
| Pairs | On | 64 | split | 2197.62 | 1933.92 | 1671.50 | 23.94% |

With circular pairs, the first dump took 4.03% to 9.06% longer for four services and saved 17.68% to 23.94% for 64 against pinned PHP. The ordinary control took 5.73% to 18.03% longer for four services and saved 10.94% to 13.04% for 64.

The twelve method cases saved 13.61% to 78.75% in CPU time against PHP and saved 22.59% to 62.25% against the preceding revision. Repeated generation of whole containers with cycles saved 20.42% to 24.56% against PHP and saved 6.27% to 9.13% against the preceding revision in CPU time. Elapsed time for the same complete containers saved 20.34% to 24.87% against PHP.

### Cached application after circular service changes

The storefront ran 21 alternating rounds of 35 batches with 18 requests per batch, Doctrine ORM, SQLite and Twig.
Response digests and persisted data matched the reference. Times are medians in milliseconds per batch.

| Preload | PHP CPU ms | Current CPU ms | PHP elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: |
| Off | 2.652 | 2.098 | 3.239 | 2.450 |
| On | 2.493 | 2.326 | 3.165 | 2.749 |

These requests reuse the compiled container. The comparison measures the whole extension. Engine and scheduling costs affect elapsed time, so these medians do not isolate circular service generation. Full component performance and FrameworkBundle integration remain open.

## Object factories

A page service can use a shared factory such as `[new Reference('maker'), 'create']` or an invokable service. When [PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) reaches an object call, the [Rust renderer](src/dependency_injection/object_factories.rs) appends the method and opening parenthesis to the current receiver. The [adapter](src/dependency_injection.rs) shares receiver selection with object configurators. It resolves ordinary and typed references using the current service tables and checks the identity of inline definitions assigned to local variables.

PHP still validates the method, selects lazy and first-class callables, and handles return statements and suffixes. The final `implode` stays at one PHP call site for both execution paths. That preserves namespace function binding for a reflected closure even if the first call used a fallback and a later call uses Rust. Missing bindings are recorded only after PHP successfully formats the call. Custom storage, subclasses with callbacks and unsupported inputs use the PHP path. The helper retains no service objects between calls.

### Object factory checks

- [Eight additional tests](tests/ObjectFactoriesTest.php) cover aliases, reassigned local variables, object identity, errors, synthetic services, first-class callables and custom storage. The [direct check](integration/di-object-factories.php) changes the receiver and method over 512 calls and checks that the last local definition can be released.
- The [controller check](integration/di-object-factories-controller.php) builds list and detail pages using `create` and `__invoke`. It checks shared and non-shared dependencies, the current tenant, optional setters and a static configurator after resets. All nine generated files agreed byte for byte on pinned PHP, the PHP fallback and the extension, on release and debug PHP with and without preload.
- An isolated build deliberately emitted the wrong method. It caused seven failures and one error in the original DI suite and six failures among the eight new tests. The controller check rejected it in both preload modes.

With this revision, both preload modes matched 2,247 DI cases, 783 Config cases, 2,806 HttpKernel cases and 549 lifecycle cases. All 8,825 protected files stayed unchanged. Comparison runs covered 9,600 inputs, twelve namespace override sequences, 24 JIT configurations and 19,200 cases per PHP-FPM worker with 24 garbage collection checks. All 360 Rust tests passed along with formatting, Clippy, rustdoc and dependency checks. PHPStan reported 22 diagnostics on PhpDumper, unchanged from the previous revision and one fewer than pinned PHP.

### Object factory measurements

After building the release extension, run the [benchmark](benchmarks/di-object-factories.php) with

```sh
python3 rust/tools/benchmark-json-controller.py --container-object-factories --rounds 21 --iterations 1024 --extension rust/target/release/libsymfony_rust.dylib
```

The first twelve cases time complete factory expressions after three warmups. They verify the full PHP output and check that the native helper supplies the expected prefix. The next eight generate complete containers with public services. The final four include nested definitions and a shared catalog. These last twelve cases serve as controls. The separate synthetic tenant workload below uses object factories in complete containers.

Values are medians across 21 rounds. The user CPU runs rotate pinned PHP, revision `6fa931e23a` and this build. The first three numeric columns omit preload. The elapsed column uses a separate run against pinned PHP without preload. Positive percentages indicate time saved against pinned PHP.

| Case | PHP µs | Previous µs | Current µs | CPU saved | CPU saved with preload | Elapsed saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| local | 0.503 | 0.507 | 0.359 | 28.69% | 28.96% | 29.29% |
| container | 0.439 | 0.426 | 0.374 | 14.69% | 13.86% | 13.90% |
| shared | 1.770 | 1.111 | 0.535 | 69.78% | 68.90% | 68.90% |
| synthetic | 0.930 | 0.605 | 0.505 | 45.64% | 45.51% | 45.23% |
| alias | 2.186 | 1.467 | 0.775 | 64.57% | 63.73% | 63.75% |
| typed | 1.751 | 1.139 | 0.537 | 69.33% | 68.82% | 68.74% |
| named | 1.238 | 0.818 | 0.676 | 45.38% | 45.11% | 45.89% |
| mixed | 3.145 | 1.250 | 1.154 | 63.30% | 63.07% | 63.00% |
| method | 0.990 | 0.604 | 0.508 | 48.70% | 48.74% | 48.71% |
| fresh | 1.361 | 0.841 | 0.747 | 45.10% | 44.21% | 44.13% |
| optional | 0.814 | 0.567 | 0.466 | 42.78% | 42.38% | 42.43% |
| list | 3.064 | 1.482 | 0.897 | 70.73% | 70.27% | 70.42% |
| single 1 | 18.867 | 15.688 | 15.938 | 15.53% | 16.36% | 16.88% |
| split 1 | 31.188 | 28.207 | 29.551 | 5.25% | 8.77% | 9.11% |
| single 4 | 54.438 | 47.516 | 48.828 | 10.30% | 13.35% | 13.95% |
| split 4 | 73.812 | 64.672 | 70.484 | 4.51% | 12.10% | 12.49% |
| single 64 | 671.000 | 554.750 | 557.500 | 16.92% | 17.29% | 17.24% |
| split 64 | 761.250 | 649.250 | 656.250 | 13.79% | 15.03% | 15.73% |
| single 256 | 2648.000 | 2208.333 | 2187.667 | 17.38% | 18.03% | 18.14% |
| split 256 | 3027.667 | 2486.667 | 2504.667 | 17.27% | 17.07% | 16.68% |
| nested single 4 | 113.375 | 87.719 | 87.750 | 22.60% | 18.92% | 19.21% |
| nested split 4 | 131.500 | 110.500 | 110.438 | 16.02% | 17.17% | 14.29% |
| nested single 64 | 1361.500 | 1115.250 | 1103.500 | 18.95% | 16.96% | 17.06% |
| nested split 64 | 1455.000 | 1208.500 | 1214.000 | 16.56% | 15.87% | 16.34% |

### Object factories with a synthetic tenant

A separate run generated a complete container with four or 64 public ArrayObject services. A shared object factory received a list for each service with an integer, a boolean, a shared catalog with a currency property, a synthetic tenant and a non-shared order line with a quantity property. Each definition also specified a quantity property, an offsetSet call guarded by the current tenant’s initialization state and a static configurator. This test compares generated code only. The controller check above executes the full lifecycle. The timer covered construction of the dumper and generation after an untimed first dump, with CLI OPcache enabled and no preload. Each of 21 rotating rounds included 256 dumps with four additional services or 16 with 64. The three builds produced identical code in both layouts. Times are medians in microseconds.

| Services | Layout | PHP CPU | Previous CPU | Current CPU | PHP elapsed | Previous elapsed | Current elapsed | Elapsed saved vs PHP |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 4 | single | 206.59 | 148.28 | 141.35 | 213.39 | 155.32 | 143.82 | 32.60% |
| 4 | split | 226.63 | 172.68 | 171.25 | 242.64 | 179.67 | 187.08 | 22.90% |
| 64 | single | 2193.38 | 1601.31 | 1544.62 | 2194.29 | 1620.70 | 1545.65 | 29.56% |
| 64 | split | 2336.81 | 1752.06 | 1651.00 | 2363.92 | 1848.42 | 1662.11 | 29.69% |

### First PHP-FPM dump with object factories

Each request rebuilt the shared factory, catalog, tenant, line and either four or 64 page definitions. The timer included constructing PhpDumper and generating the container after compilation. All three workers returned identical cache digests and the expected number of factory calls, conditional setters and configurators. Values are medians over 105 requests following a warmup in each configuration.

| Preload | Pages | Cache | PHP µs | Previous µs | Current µs | Elapsed saved vs PHP | Elapsed saved vs previous |
| --- | ---: | --- | ---: | ---: | ---: | ---: | ---: |
| Off | 4 | single | 336.71 | 349.25 | 351.88 | -4.50% | -0.75% |
| Off | 4 | split | 392.04 | 385.12 | 385.42 | 1.69% | -0.08% |
| Off | 64 | single | 2511.42 | 1970.21 | 1858.71 | 25.99% | 5.66% |
| Off | 64 | split | 2671.21 | 2259.42 | 2082.04 | 22.06% | 7.85% |
| On | 4 | single | 360.42 | 371.46 | 368.29 | -2.18% | 0.85% |
| On | 4 | split | 429.08 | 417.79 | 410.67 | 4.29% | 1.71% |
| On | 64 | single | 2756.29 | 2198.88 | 2028.79 | 26.39% | 7.74% |
| On | 64 | split | 2974.83 | 2138.25 | 2179.46 | 26.74% | -1.93% |

### First dump controls for object factories

These runs use the public definitions from the class literal benchmark. Fresh CLI processes compiled the builder before starting the timer. Each process constructed a new dumper, called it once and compared a digest of the complete generated code with pinned PHP. All digests agreed.
The first series loaded PhpDumper in advance across all three builds. The second included the first class load through the same loader for all three builds.
Each cell is a median elapsed time in milliseconds over 21 processes, with CLI OPcache enabled and no preload.

| Class load timed | Service count | Cache | PHP ms | Previous ms | Current ms | Elapsed saved vs PHP |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| No | 4 | single | 1.730 | 1.831 | 1.704 | 1.51% |
| No | 4 | split | 1.764 | 1.875 | 1.776 | -0.69% |
| No | 64 | single | 2.380 | 2.267 | 2.283 | 4.07% |
| No | 64 | split | 2.558 | 2.572 | 2.501 | 2.22% |
| Yes | 4 | single | 7.419 | 8.180 | 8.247 | -11.17% |
| Yes | 4 | split | 7.434 | 8.416 | 8.833 | -18.82% |
| Yes | 64 | single | 8.328 | 8.936 | 8.719 | -4.70% |
| Yes | 64 | split | 8.204 | 8.884 | 8.668 | -5.65% |

A separate PHP-FPM run used one long-lived worker per build. Each request compiled a fresh builder, timed the first dump and checked its digest. The table gives median elapsed microseconds over 105 requests per build and case after one warmup.

| Preload | Service count | Cache | PHP µs | Previous µs | Current µs | Elapsed saved vs PHP |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| Off | 4 | single | 192.00 | 215.62 | 214.54 | -11.74% |
| Off | 4 | split | 240.83 | 259.21 | 256.29 | -6.42% |
| Off | 64 | single | 847.04 | 769.46 | 769.58 | 9.14% |
| Off | 64 | split | 970.04 | 875.25 | 881.75 | 9.10% |
| On | 4 | single | 181.96 | 205.04 | 206.08 | -13.26% |
| On | 4 | split | 222.62 | 238.08 | 239.38 | -7.52% |
| On | 64 | single | 842.75 | 770.50 | 755.67 | 10.33% |
| On | 64 | split | 969.12 | 866.54 | 875.79 | 9.63% |

On PHP-FPM the first dump of the ordinary service control took 6.42% to 13.26% longer with four services and saved 9.10% to 10.33% with 64 services compared with pinned PHP. Fresh CLI processes including class loading took 4.70% to 18.82% longer.

The twelve object factory cases saved 13.90% to 70.42% in elapsed time against pinned PHP and saved 7.71% to 52.83% in CPU time against the previous revision across both preload modes. Repeated whole-container dumps saved 9.11% to 19.21% in elapsed time against pinned PHP. For the synthetic tenant workload, repeated generation saved 22.90% to 32.60% against pinned PHP and ranged from 4.12% slower to 10.08% faster against the previous revision. On the first PHP-FPM dump with the shared factory, four pages ranged from 4.50% slower to 4.29% faster against pinned PHP. For 64 pages the same comparison saved 22.06% to 26.74%. These results include loading and initialization work on the first dump.

A separate CLI run timed the class load and the following dump independently in 31 new processes per layout and build with four public services. Each row shows medians in microseconds. All generated cache digests matched. The previous source row uses the new extension with the preceding PhpDumper. The disabled row uses the current code with the object factory helper disabled.

| Layout | Build | Class load µs | First dump µs |
| --- | --- | ---: | ---: |
| single | Pinned PHP | 5688.17 | 1691.83 |
| single | Previous revision | 6270.29 | 1691.25 |
| single | Previous source | 6430.38 | 1741.08 |
| single | Disabled | 7247.04 | 1748.62 |
| single | Current | 6504.67 | 1777.00 |
| split | Pinned PHP | 5668.92 | 1729.75 |
| split | Previous revision | 6626.29 | 1799.58 |
| split | Previous source | 6313.62 | 1788.58 |
| split | Disabled | 6280.46 | 1735.96 |
| split | Current | 6946.12 | 1791.96 |

Compiling the PHP source contributes to the cost in a fresh CLI process. The first dump of a small container remains an open performance issue.

### Object factory diagnostics in PHP-FPM

Each worker handled 105 measured requests after a warmup using four services without preload. Each request compiled the builder, then created two separate dumpers for it. The timer covered construction of each dumper and its dump. Both outputs matched each other and every worker returned the same digest for each layout.

The pinned dumper control uses the current builder and extension with only PhpDumper loaded from the pinned sources. The disabled control uses the branch and its extension with the 21 native functions imported by PhpDumper disabled. Values are median elapsed microseconds.

| Build | Single first | Single second | Split first | Split second |
| --- | ---: | ---: | ---: | ---: |
| Pinned PHP | 196.83 | 76.88 | 247.25 | 107.96 |
| Branch PHP without extension | 215.50 | 81.12 | 257.25 | 109.21 |
| Pinned dumper on branch with extension | 210.33 | 78.71 | 250.62 | 107.67 |
| Branch with dumper helpers disabled | 223.38 | 82.75 | 262.96 | 111.67 |
| Current | 221.92 | 71.38 | 263.71 | 101.54 |

Compared with pinned PHP, the first dump took 6.66% to 12.74% longer with this revision, took 6.35% to 13.48% longer with all 21 dumper helpers disabled and took 1.37% to 6.86% longer with the pinned dumper on the branch. The second dump with all helpers enabled saved 5.94% to 7.15%. These controls use ordinary services and static factories. The results include changes outside the new object factory path.

### Cached application with object factories

The storefront ran 21 alternating rounds of 35 batches with 18 requests per batch, Doctrine ORM, SQLite and Twig.
Response digests and persisted data matched the reference. Times are medians in milliseconds per batch.

| Preload | PHP CPU ms | Current CPU ms | PHP elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: |
| Off | 1.875 | 1.648 | 1.992 | 1.735 |
| On | 1.835 | 1.568 | 1.932 | 1.576 |

These requests reuse the compiled container. The comparison measures the whole extension. Engine and scheduling costs affect elapsed time, so these medians do not isolate the factory renderer. Full component performance and FrameworkBundle integration remain open.

## Optional service conditions

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) uses [Rust](src/dependency_injection/service_conditionals.rs) to find the service checks for optional setters and iterator entries. The extension traverses an ordinary argument tree once and builds two ordered lists. Duplicates collapse within each list. A service can appear in both.

The first list checks whether a service has already been initialized. An unknown definition makes the whole condition false. Otherwise the current visibility selects the public or private service array. The second list tests availability through the container and skips existing private definitions. Both checks use the ID as written, even when it is an alias.

Rust reads exact references and the current definition table. It returns an array of PHP expressions or false for an impossible condition. A custom reference, a lazy object, an unsupported value, a string requiring multiline export or a traversal over budget leaves the operation to PHP. The scan limits depth to 32, visited values to 4,096, distinct checks to 64 and each ID to 4,096 bytes.

PHP retains the first calls that bind namespace functions. A first version returned the joined string directly. A reflected closure and a normal method call shared a flag but had separate function caches. Defining a local implode later caused an extra callback when an unusual ID required PHP. The two paths now join their expressions at the original PHP call site. The [regression check](integration/di-service-conditionals.php) exercises both paths, 512 visibility changes, reference lifetime and fallback before callbacks.

### Optional service checks

[Eight tests](tests/ServiceConditionalsTest.php) add 23 assertions for ordering, aliases, repeated and numeric IDs, visibility changes, indentation, short circuits and nested arrays. The [controller check](integration/di-service-conditionals-controller.php) injects a synthetic tenant into two controllers. An optional setter verifies that the current tenant is the one supplied to the constructor. Its effect must be visible to the configurator and the response on every reset.

The eight generated files matched pinned PHP byte for byte with release and debug PHP, with and without preload. An isolated build using a wrong service array failed three original cases and two supplemental cases. Both controller cache checks rejected it. The corrected build matched 2,247 DependencyInjection cases with 4,974 assertions and ten unchanged skips, 783 Config cases, 2,806 HttpKernel cases and 541 lifecycle cases. All 8,825 protected files remained unchanged.

The differential checks covered 9,600 generated inputs, twelve namespace override sequences, 24 JIT configurations and 19,200 cases per PHP-FPM worker with 24 garbage collection checks. The 356 Rust tests, formatting, Clippy, rustdoc and dependency checks passed. PHPStan reported the same 22 diagnostics on PhpDumper as on the previous revision, with one fewer than pinned PHP.

### Optional service measurements

After building the release extension, run the [benchmark](benchmarks/di-service-conditionals.php) with

```sh
python3 rust/tools/benchmark-json-controller.py --container-service-conditionals --rounds 21 --iterations 1024 --extension rust/target/release/libsymfony_rust.dylib
```

The first twelve cases measure complete conditions after three warmups. Each checks the PHP text, including the join, and verifies that the native helper can supply the expected result. The next eight generate whole containers with public services. The final four include nested definitions and a shared catalog.

Values are medians across 21 rounds. The user CPU runs rotate pinned PHP, revision `9e34202d64` and this build. The first three numeric columns omit preload. The elapsed column uses a separate run against pinned PHP without preload. Positive percentages indicate time saved against pinned PHP.

| Case | PHP µs | Previous µs | Current µs | CPU saved | CPU saved with preload | Elapsed saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| plain | 0.420 | 0.409 | 0.073 | 82.49% | 82.56% | 82.78% |
| required | 0.232 | 0.227 | 0.072 | 68.95% | 68.47% | 68.99% |
| direct | 0.437 | 0.415 | 0.184 | 57.93% | 57.68% | 57.96% |
| initialized | 0.602 | 0.579 | 0.187 | 68.97% | 68.61% | 68.79% |
| available | 0.593 | 0.573 | 0.181 | 69.45% | 69.25% | 69.92% |
| private | 0.601 | 0.592 | 0.184 | 69.42% | 69.25% | 69.63% |
| missing | 0.234 | 0.225 | 0.066 | 71.74% | 71.95% | 71.92% |
| alias | 0.534 | 0.520 | 0.176 | 67.12% | 66.94% | 66.54% |
| numeric | 0.529 | 0.510 | 0.174 | 67.07% | 66.81% | 66.92% |
| mixed | 1.638 | 1.605 | 0.398 | 75.72% | 75.49% | 75.51% |
| nested | 2.199 | 2.171 | 0.363 | 83.52% | 83.33% | 82.92% |
| repeated | 6.556 | 6.548 | 0.789 | 87.97% | 88.36% | 87.63% |
| single 1 | 19.539 | 16.418 | 16.320 | 16.47% | 15.89% | 9.32% |
| split 1 | 32.102 | 29.613 | 29.266 | 8.83% | 8.86% | 3.71% |
| single 4 | 56.812 | 49.031 | 49.312 | 13.20% | 13.03% | 12.70% |
| split 4 | 75.469 | 67.047 | 67.344 | 10.77% | 11.72% | 11.92% |
| single 64 | 696.500 | 575.500 | 576.250 | 17.26% | 17.56% | 17.18% |
| split 64 | 779.000 | 664.250 | 660.250 | 15.24% | 15.24% | 15.41% |
| single 256 | 2745.667 | 2236.000 | 2236.000 | 18.56% | 18.30% | 17.86% |
| split 256 | 3046.667 | 2535.333 | 2568.000 | 15.71% | 16.27% | 15.68% |
| nested single 4 | 110.953 | 91.188 | 91.781 | 17.28% | 19.09% | 12.76% |
| nested split 4 | 133.344 | 115.141 | 117.375 | 11.98% | 14.37% | 11.94% |
| nested single 64 | 1368.000 | 1138.250 | 1139.250 | 16.72% | 17.86% | 20.97% |
| nested split 64 | 1464.500 | 1231.000 | 1219.750 | 16.71% | 17.27% | 18.20% |

### Optional calls with a synthetic tenant

A separate run generated a complete container with four or 64 public ArrayObject services. Each received a list with an integer, a boolean, a shared catalog with a currency property, a synthetic tenant and a non-shared order line with a quantity property. Each definition also specified a quantity property, an offsetSet call guarded by the current tenant’s initialization state and a static configurator. This test compares generated code only. The controller check above executes the full lifecycle. The timer covered construction of the dumper and generation after an untimed first dump, with CLI OPcache enabled and no preload. Each of 21 rotating rounds included 256 dumps with four additional services or 16 with 64. The three builds produced identical code in both layouts. Times are medians in microseconds.

| Services | Layout | PHP CPU | Previous CPU | Current CPU | PHP elapsed | Previous elapsed | Current elapsed | Elapsed saved vs PHP |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 4 | single | 153.79 | 114.58 | 111.09 | 155.34 | 115.59 | 111.75 | 28.06% |
| 4 | split | 176.86 | 137.96 | 134.89 | 182.22 | 142.34 | 138.61 | 23.94% |
| 64 | single | 1721.44 | 1287.81 | 1247.56 | 1740.42 | 1301.47 | 1263.27 | 27.42% |
| 64 | split | 1821.62 | 1373.56 | 1343.19 | 1842.65 | 1386.16 | 1357.24 | 26.34% |

### First dump with optional services

These runs use the public definitions from the class literal benchmark. Fresh CLI processes compiled the builder before starting the timer. Each process constructed a new dumper, called it once and compared a digest of the complete generated code with pinned PHP. All digests agreed.
The first series loaded PhpDumper in advance across all three builds. The second included the first class load through the same loader for all three builds.
Each cell is a median elapsed time in milliseconds over 21 processes, with CLI OPcache enabled and no preload.

| Class load timed | Service count | Cache | PHP ms | Previous ms | Current ms | Elapsed saved vs PHP |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| No | 4 | single | 1.741 | 1.633 | 1.753 | -0.69% |
| No | 4 | split | 1.679 | 1.679 | 1.715 | -2.13% |
| No | 64 | single | 2.290 | 2.146 | 2.247 | 1.84% |
| No | 64 | split | 2.360 | 2.263 | 2.280 | 3.36% |
| Yes | 4 | single | 7.285 | 7.901 | 8.004 | -9.87% |
| Yes | 4 | split | 7.671 | 8.740 | 8.408 | -9.61% |
| Yes | 64 | single | 8.105 | 8.533 | 8.662 | -6.87% |
| Yes | 64 | split | 8.106 | 8.562 | 9.013 | -11.18% |

A separate PHP-FPM run used one long-lived worker per build. Each request compiled a fresh builder, timed the first dump and checked its digest. The table gives median elapsed microseconds over 105 requests per build and case after one warmup.

| Preload | Service count | Cache | PHP µs | Previous µs | Current µs | Elapsed saved vs PHP |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| Off | 4 | single | 151.58 | 168.38 | 164.21 | -8.33% |
| Off | 4 | split | 162.79 | 169.75 | 173.83 | -6.78% |
| Off | 64 | single | 742.29 | 664.50 | 651.46 | 12.24% |
| Off | 64 | split | 859.04 | 761.79 | 758.83 | 11.67% |
| On | 4 | single | 129.83 | 139.50 | 137.46 | -5.87% |
| On | 4 | split | 162.83 | 170.12 | 171.54 | -5.35% |
| On | 64 | single | 737.04 | 641.00 | 640.25 | 13.13% |
| On | 64 | split | 840.67 | 766.96 | 757.08 | 9.94% |

On PHP-FPM the first dump took 5.35% to 8.33% longer with four services and saved 9.94% to 13.13% with 64 services compared with pinned PHP. Fresh CLI processes including class loading took 6.87% to 11.18% longer.

The twelve condition cases saved 57.96% to 87.63% in elapsed time against pinned PHP and saved 55.65% to 88.16% in CPU time against the previous revision across both preload modes. Repeated whole-container dumps saved 3.71% to 20.97% in elapsed time against pinned PHP. For the synthetic tenant workload, generation saved 23.94% to 28.06% against pinned PHP and saved 2.09% to 3.33% against the previous revision.

A separate CLI run timed the class load and the following dump independently in 31 new processes per layout and build with four public services. Each row shows medians in microseconds. All generated cache digests matched. The previous source row uses the new extension with the preceding PhpDumper. The disabled row uses the current code with the service condition helper disabled.

| Layout | Build | Class load µs | First dump µs |
| --- | --- | ---: | ---: |
| single | Pinned PHP | 5285.08 | 1498.08 |
| single | Previous revision | 5832.83 | 1525.58 |
| single | Previous source | 5778.46 | 1546.08 |
| single | Disabled | 5878.46 | 1556.00 |
| single | Current | 5856.58 | 1501.04 |
| split | Pinned PHP | 5365.38 | 1558.92 |
| split | Previous revision | 5813.62 | 1549.00 |
| split | Previous source | 5803.25 | 1560.12 |
| split | Disabled | 5790.54 | 1551.21 |
| split | Current | 5824.88 | 1555.04 |

Compiling the PHP source contributes to the cost in a fresh CLI process. The first dump of a small container remains an open performance issue.

### First and second dumps in one PHP-FPM request

Each worker handled 105 measured requests after a warmup using four services without preload. Each request compiled the builder, then created two separate dumpers for it. The timer covered construction of each dumper and its dump. Both outputs matched each other and every worker returned the same digest for each layout.

The pinned dumper control uses the current builder and extension with only PhpDumper loaded from the pinned sources. The disabled control uses the branch and its extension with the 20 native functions imported by PhpDumper disabled. Values are median elapsed microseconds.

| Build | Single first | Single second | Split first | Split second |
| --- | ---: | ---: | ---: | ---: |
| Pinned PHP | 142.00 | 67.29 | 177.62 | 92.71 |
| Branch PHP without extension | 158.46 | 71.96 | 194.33 | 97.17 |
| Pinned dumper on branch with extension | 150.12 | 68.88 | 186.62 | 93.92 |
| Branch with dumper helpers disabled | 154.04 | 72.50 | 187.58 | 96.88 |
| Current | 151.00 | 61.04 | 192.38 | 87.08 |

With all 20 helpers disabled, the first dump still took longer than pinned PHP in both layouts. The control using the pinned dumper on the branch also retained part of the cost. The second dump with all helpers enabled saved 6.1% to 9.3% against pinned PHP. These controls separate repeated generation from first-use costs without attributing the entire difference to the condition scan.

### Cached application with optional service conditions

The storefront ran 21 alternating rounds of 35 batches with 18 requests per batch, Doctrine ORM, SQLite and Twig.
Response digests and persisted data matched the reference. Times are medians in milliseconds per batch.

| Preload | PHP CPU ms | Current CPU ms | PHP elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: |
| Off | 1.548 | 1.392 | 1.551 | 1.398 |
| On | 1.585 | 1.446 | 1.593 | 1.452 |

These requests reuse the compiled container. The comparison measures the whole extension. Full component performance and FrameworkBundle integration remain open.

## Service setup

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) uses [Rust](src/dependency_injection/service_setup.rs) to generate property assignments, method calls and array configurators. The generated container remains ordinary PHP. A controller may use a constructor or factory, receive properties and setters, then pass through a configurator. No application code needs to call the new extension functions.

Each native call renders a batch in a private buffer. It preserves byte strings, property keys, named arguments, method order and the assignment produced by a method that returns a replacement instance. The renderer reads current references, local variables and exported classes through the same tables as constructor arguments. An unsupported entry discards the batch before PHP runs the original loop. Output is limited to 1 MiB and traversal to 4,096 values and 32 nested levels.

The first use of a set of namespace functions runs through PHP. The dumper remembers its bindings only after successful completion. Custom method lists retain both reads of the PHP getter. PHP still handles conditional calls on optional services, publication of a circular instance by the final replacement method, dynamic configurators and uncached classes. A configurator that names a service or local definition uses an instance call. A cached literal class uses a static call.

### Service setup checks

[Eight tests](tests/ServiceSetupTest.php) add 25 assertions for keys, order, replacement instances, conditional calls, observable getters, configurator targets, local variables and exceptions. The [direct check](integration/di-service-setup.php) alternates 512 updates on one definition. It also checks that a late unsupported value or nested optional reference causes the whole native batch to fall back.

The [controller check](integration/di-service-setup-controller.php) compiles two controllers sharing a catalog. Each has a synthetic tenant, a distinct order line, a scale property, a setter and a static configurator. The final response includes the configured quantity. All eight files matched pinned PHP byte for byte with and without the extension, on both release and debug PHP with both preload settings. A private build that changed the property and method receiver syntax failed three new tests and the original DependencyInjection suite. Both controller cache checks rejected that build.

The correct build matched 2,247 DependencyInjection cases with 4,974 assertions and ten unchanged skips, 783 Config cases, 2,806 HttpKernel cases and 533 lifecycle cases. The 8,825 protected files remained unchanged. The 352 Rust tests, formatting, Clippy, rustdoc and dependency checks passed. PHPStan reported 22 diagnostics on the dumper, the same set as on the preceding revision, with one fewer than pinned PHP.

Comparisons covered 9,600 generated cases, twelve sequences with namespace overrides, 24 JIT configurations and 19,200 cases per reused PHP-FPM worker with 24 garbage collection checks.

### Service setup measurements

After building the release extension, run the [benchmark](benchmarks/di-service-setup.php) with

```sh
python3 rust/tools/benchmark-json-controller.py --container-service-setup --rounds 21 --iterations 1024 --extension rust/target/release/libsymfony_rust.dylib
```

The first twelve cases measure setup statements after three warmups. Each checks both the final PHP text and the result of the native helper. The next eight cases generate whole containers with public services. The last four include nested definitions and a shared catalog.

Values are medians across 21 rounds. The user CPU runs rotate pinned PHP, revision `a03fbae001` and this build. The first three numeric columns omit preload. The elapsed column uses a separate run against pinned PHP without preload. Positive percentages indicate time saved against pinned PHP.

| Case | PHP µs | Previous µs | Current µs | CPU saved | CPU saved with preload | Elapsed saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| integer | 0.313 | 0.320 | 0.204 | 34.89% | 35.07% | 35.34% |
| text | 0.405 | 0.405 | 0.201 | 50.27% | 49.58% | 49.71% |
| mixed | 0.869 | 0.873 | 0.315 | 63.69% | 63.51% | 63.50% |
| map | 2.052 | 2.055 | 0.409 | 80.05% | 80.27% | 79.94% |
| shared | 1.582 | 0.941 | 0.432 | 72.67% | 72.53% | 72.45% |
| setter | 0.636 | 0.572 | 0.217 | 65.87% | 65.80% | 65.77% |
| wither | 1.127 | 0.788 | 0.319 | 71.68% | 71.58% | 71.68% |
| calls | 0.880 | 0.834 | 0.268 | 69.53% | 69.31% | 69.73% |
| inject | 2.417 | 1.073 | 0.492 | 79.64% | 79.49% | 79.14% |
| static | 0.615 | 0.538 | 0.251 | 59.18% | 59.42% | 58.95% |
| local | 0.390 | 0.385 | 0.225 | 42.40% | 40.74% | 40.81% |
| service | 1.592 | 0.947 | 0.417 | 73.84% | 73.94% | 73.78% |
| single 1 | 18.762 | 15.543 | 15.449 | 17.66% | 18.81% | 15.22% |
| split 1 | 30.719 | 27.887 | 28.133 | 8.42% | 8.20% | 8.42% |
| single 4 | 54.594 | 45.984 | 45.766 | 16.17% | 13.07% | 13.30% |
| split 4 | 71.875 | 64.922 | 63.359 | 11.85% | 13.43% | 11.85% |
| single 64 | 671.750 | 533.750 | 540.000 | 19.61% | 19.53% | 15.88% |
| split 64 | 747.250 | 616.750 | 636.500 | 14.82% | 16.55% | 15.56% |
| single 256 | 2561.333 | 2119.333 | 2157.000 | 15.79% | 16.81% | 17.64% |
| split 256 | 2880.667 | 2412.333 | 2439.667 | 15.31% | 16.18% | 14.88% |
| nested single 4 | 106.969 | 86.422 | 86.562 | 19.08% | 19.02% | 19.02% |
| nested split 4 | 127.891 | 109.922 | 109.969 | 14.01% | 14.00% | 12.70% |
| nested single 64 | 1347.500 | 1077.250 | 1077.500 | 20.04% | 17.75% | 14.67% |
| nested split 64 | 1395.250 | 1171.000 | 1170.000 | 16.14% | 15.97% | 13.38% |

### Service setup with a synthetic tenant

A separate run generated a complete container with four or 64 public ArrayObject services. Each received a list with an integer, a boolean, a shared catalog with a currency property, a synthetic tenant and a non-shared order line with a quantity property. Each definition also specified a quantity property, an offsetSet call and a static configurator. This test compares generated code only. The controller check above executes the full lifecycle. The timer covered construction of the dumper and generation after an untimed first dump, with CLI OPcache enabled and no preload. Each of 21 rotating rounds included 256 dumps with four additional services or 16 with 64. The three builds produced identical code in both layouts. Times are medians in microseconds.

| Services | Layout | PHP CPU | Previous CPU | Current CPU | PHP elapsed | Previous elapsed | Current elapsed | Elapsed saved vs PHP |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 4 | single | 145.30 | 107.61 | 103.66 | 146.64 | 108.79 | 104.76 | 28.56% |
| 4 | split | 170.12 | 133.02 | 129.01 | 175.09 | 138.00 | 134.19 | 23.36% |
| 64 | single | 1625.44 | 1210.56 | 1144.38 | 1642.55 | 1224.48 | 1165.83 | 29.02% |
| 64 | split | 1729.62 | 1309.19 | 1227.00 | 1765.13 | 1334.88 | 1252.09 | 29.06% |

### First dump with service setup

These runs use the public definitions from the class literal benchmark. Fresh CLI processes compiled the builder before starting the timer. Each process constructed a new dumper, called it once and compared a digest of the complete generated code with pinned PHP. All digests agreed.
The first series loaded PhpDumper in advance across all three builds. The second included the first class load through the same loader for all three builds.
Each cell is a median elapsed time in milliseconds over 21 processes, with CLI OPcache enabled and no preload.

| Class load timed | Service count | Cache | PHP ms | Previous ms | Current ms | Elapsed saved vs PHP |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| No | 4 | single | 1.506 | 1.524 | 1.584 | -5.22% |
| No | 4 | split | 1.649 | 1.541 | 1.673 | -1.43% |
| No | 64 | single | 2.109 | 2.043 | 2.092 | 0.79% |
| No | 64 | split | 2.362 | 2.286 | 2.297 | 2.74% |
| Yes | 4 | single | 7.351 | 7.929 | 7.938 | -7.99% |
| Yes | 4 | split | 7.132 | 7.550 | 7.645 | -7.19% |
| Yes | 64 | single | 7.732 | 8.305 | 8.203 | -6.09% |
| Yes | 64 | split | 7.771 | 8.303 | 8.343 | -7.37% |

A separate PHP-FPM run used one long-lived worker per build. Each request compiled a fresh builder, timed the first dump and checked its digest. The table gives median elapsed microseconds over 105 requests per build and case after one warmup.

| Preload | Service count | Cache | PHP µs | Previous µs | Current µs | Elapsed saved vs PHP |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| Off | 4 | single | 159.12 | 180.42 | 179.62 | -12.88% |
| Off | 4 | split | 192.25 | 215.46 | 207.54 | -7.95% |
| Off | 64 | single | 779.75 | 700.04 | 701.04 | 10.09% |
| Off | 64 | split | 882.50 | 786.58 | 792.92 | 10.15% |
| On | 4 | single | 146.96 | 166.29 | 166.29 | -13.16% |
| On | 4 | split | 186.75 | 196.46 | 199.04 | -6.58% |
| On | 64 | single | 773.08 | 684.33 | 683.38 | 11.60% |
| On | 64 | split | 879.92 | 791.04 | 795.50 | 9.59% |

On PHP-FPM the first dump took 6.58% to 13.16% longer with four services and saved 9.59% to 11.60% with 64 services compared with pinned PHP. Fresh CLI processes including class loading took 6.09% to 7.99% longer.

The twelve setup cases saved 35.34% to 79.94% in elapsed time against pinned PHP and saved 35.17% to 80.33% in CPU time against the previous revision across both preload modes. Repeated whole-container dumps saved 8.42% to 19.02% in elapsed time against pinned PHP. For the synthetic tenant workload, generation saved 23.36% to 29.06% against pinned PHP and saved 2.76% to 6.20% against the previous revision.

A separate CLI run timed the class load and the following dump independently in 31 new processes per layout and build with four public services. Each row shows medians in microseconds. All generated cache digests matched. The previous source row uses the new extension with the preceding PhpDumper. The disabled row uses the current code with the three service setup helpers disabled.

| Layout | Build | Class load µs | First dump µs |
| --- | --- | ---: | ---: |
| single | Pinned PHP | 5553.92 | 1574.62 |
| single | Previous revision | 6083.46 | 1613.50 |
| single | Previous source | 6051.33 | 1624.17 |
| single | Disabled | 6152.50 | 1646.42 |
| single | Current | 6061.92 | 1636.50 |
| split | Pinned PHP | 5669.04 | 1733.12 |
| split | Previous revision | 6257.17 | 1814.54 |
| split | Previous source | 6055.46 | 1752.25 |
| split | Disabled | 6260.17 | 1881.67 |
| split | Current | 6289.00 | 1822.08 |

Compiling the PHP source contributes to the cost in a fresh CLI process. The first dump of a small container remains an open performance issue.

### Cached application after native service setup

The storefront ran 21 alternating rounds of 35 batches with 18 requests per batch, Doctrine ORM, SQLite and Twig.
Response digests and persisted data matched the reference. Times are medians in milliseconds per batch.

| Preload | PHP CPU ms | Current CPU ms | PHP elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: |
| Off | 1.671 | 1.517 | 1.678 | 1.521 |
| On | 1.723 | 1.604 | 1.725 | 1.617 |

These requests reuse the compiled container. The comparison measures the whole extension. Full component performance and FrameworkBundle integration remain open.

## Instance expressions

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) now calls [Rust](src/dependency_injection/instance_expressions.rs) to assemble a constructor or static factory expression from an exported class name and rendered arguments. PHP still evaluates the definition, validates the factory method, handles dynamic classes and lazy objects, and writes the return prefix and closing parentheses.

The first successful constructor and the first static factory with arguments run through PHP to preserve namespace bindings. The extension verifies that the class is already in the current export cache, has no placeholder and produces a valid literal. It accepts a static method on a class or a plain constructor. It leaves directory substitutions, callbacks, references that require PHP, custom storage and invalid identifiers to the original code. The renderer limits the list to 4,096 arguments and the output to 1 MiB.

A compiler pass can inline a non-shared service. When the dumper has already assigned that definition to a local variable, rendering a reference to the same object should use the variable. Discarding the native batch in this case made the preceding revision slower on the synthetic tenant workload. The extension now looks up the exact definition in the current SplObjectStorage through SPL's own handler. A definition with errors still goes back to PHP. The lookup takes a temporary copy of the variable and releases it before returning. Neither the storage nor a PHP object survives the native call in Rust.

### Instance expression checks

[Eight tests](tests/InstanceExpressionsTest.php) add 22 assertions for constructors, factories, late changes to a class, placeholders, object identity, changing scopes and exceptions. The [direct check](integration/di-instance-expressions.php) alternates constructors and static factories over 512 replacements and checks a weak reference after every removal. A storage subclass whose getter throws verifies that the native lookup declines custom handlers.

The [controller example](integration/di-instance-expressions-controller.php) creates one controller through a static factory and its sibling through a constructor. Each receives its own order line, the same catalog and the current tenant. PHP and Rust each produced and executed both cache layouts. The eight files matched pinned PHP byte for byte. Results agreed with release and debug PHP, with and without preload.

An isolated build inserted a wrong namespace before the generated constructor class. The original suite did not detect that change. Three new tests failed and the controller check rejected the cache in both preload modes. With the correct build, DependencyInjection matched 2,247 cases, 4,974 assertions and ten unchanged skips. Config, HttpKernel and service lifecycle checks matched 783, 2,806 and 525 cases respectively. All 8,825 protected files remained unchanged.

Comparisons covered 9,600 generated cases, twelve namespace override sequences, 24 JIT configurations and 19,200 cases per PHP-FPM worker with 24 garbage collection checks. All 348 Rust tests passed, along with formatting, Clippy, rustdoc and dependency checks. PHPStan reported the same 22 diagnostics as the previous revision, compared with 23 on pinned PHP.

### Instance expression measurements

After building the release extension, run the [benchmark](benchmarks/di-instance-expressions.php) with

```sh
python3 rust/tools/benchmark-json-controller.py --container-instance-expressions --rounds 21 --iterations 1024 --extension rust/target/release/libsymfony_rust.dylib
```

The first ten cases measure complete expressions after three warmups. Each checks both the final string and the result of the native helper. The next eight cases generate whole containers with public services. The final four include nested definitions and a shared catalog.

Values are medians across 21 rounds. The user CPU runs rotate pinned PHP, revision `bccbdca670` and this build. The first three numeric columns omit preload. The elapsed column uses a separate run against pinned PHP without preload. Positive percentages indicate time saved against pinned PHP.

| Case | PHP µs | Previous µs | Current µs | CPU saved | CPU saved with preload | Elapsed saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| empty | 0.616 | 0.560 | 0.211 | 65.73% | 66.26% | 66.14% |
| qualified | 0.656 | 0.572 | 0.219 | 66.57% | 67.02% | 66.72% |
| binary | 0.655 | 0.567 | 0.218 | 66.67% | 67.21% | 67.37% |
| named | 1.220 | 0.861 | 0.536 | 56.05% | 56.31% | 56.72% |
| text | 1.000 | 0.789 | 0.425 | 57.45% | 57.85% | 58.58% |
| local | 0.954 | 1.034 | 0.445 | 53.33% | 54.28% | 54.86% |
| nested | 1.727 | 1.982 | 0.603 | 65.07% | 65.74% | 66.60% |
| shared | 2.191 | 1.063 | 0.756 | 65.47% | 65.84% | 66.02% |
| static | 1.249 | 0.926 | 0.496 | 60.27% | 60.55% | 60.72% |
| factory | 1.382 | 1.475 | 0.631 | 54.36% | 54.41% | 54.67% |
| single 1 | 18.695 | 16.180 | 15.785 | 15.57% | 16.42% | 13.62% |
| split 1 | 31.270 | 29.352 | 28.570 | 8.63% | 10.49% | 8.09% |
| single 4 | 55.562 | 48.562 | 48.297 | 13.08% | 13.45% | 11.67% |
| split 4 | 75.250 | 66.484 | 64.688 | 14.04% | 13.54% | 12.35% |
| single 64 | 677.750 | 573.000 | 555.750 | 18.00% | 18.64% | 19.93% |
| split 64 | 757.750 | 656.250 | 642.000 | 15.28% | 16.79% | 19.60% |
| single 256 | 2679.667 | 2265.333 | 2194.667 | 18.10% | 16.85% | 18.18% |
| split 256 | 2945.333 | 2575.333 | 2476.667 | 15.91% | 16.31% | 15.36% |
| nested single 4 | 107.297 | 94.344 | 89.969 | 16.15% | 18.06% | 19.08% |
| nested split 4 | 131.641 | 116.422 | 114.078 | 13.34% | 14.01% | 14.13% |
| nested single 64 | 1325.000 | 1186.000 | 1130.500 | 14.68% | 18.38% | 17.03% |
| nested split 64 | 1437.750 | 1289.250 | 1210.500 | 15.81% | 18.54% | 16.43% |

### Instance generation with a synthetic tenant

A separate run generated a complete container with four or 64 public ArrayObject services. Each received a list with an integer, a boolean, a shared catalog with a currency property, a synthetic tenant and a non-shared order line with a quantity property. The timer covered construction of the dumper and generation after an untimed first dump, with CLI OPcache enabled and no preload. Each of 21 rotating rounds included 256 dumps with four additional services or 16 with 64. The three builds produced identical code in both layouts. Times are medians in microseconds.

| Services | Layout | PHP CPU | Previous CPU | Current CPU | PHP elapsed | Previous elapsed | Current elapsed | Elapsed saved vs PHP |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 4 | single | 126.32 | 107.97 | 94.38 | 127.73 | 108.93 | 95.69 | 25.08% |
| 4 | split | 149.80 | 131.85 | 118.27 | 154.74 | 136.37 | 122.45 | 20.87% |
| 64 | single | 1366.31 | 1201.31 | 1021.88 | 1381.17 | 1213.01 | 1030.52 | 25.39% |
| 64 | split | 1455.94 | 1295.56 | 1108.12 | 1482.64 | 1322.13 | 1127.25 | 23.97% |

### First dump with instance expressions

These runs use the public definitions from the class literal benchmark. Fresh CLI processes compiled the builder before starting the timer. Each process constructed a new dumper, called it once and compared a digest of the complete generated code with pinned PHP. All digests agreed.
The first series loaded PhpDumper in advance across all three builds. The second included the first class load through the same loader for all three builds.
Each cell is a median elapsed time in milliseconds over 21 processes, with CLI OPcache enabled and no preload.

| Class load timed | Service count | Cache | PHP ms | Previous ms | Current ms | Elapsed saved vs PHP |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| No | 4 | single | 1.596 | 1.645 | 1.704 | -6.76% |
| No | 4 | split | 1.882 | 1.710 | 1.745 | 7.32% |
| No | 64 | single | 2.162 | 2.182 | 2.180 | -0.84% |
| No | 64 | split | 2.304 | 2.261 | 2.223 | 3.51% |
| Yes | 4 | single | 7.152 | 7.489 | 7.638 | -6.80% |
| Yes | 4 | split | 7.233 | 7.555 | 7.728 | -6.85% |
| Yes | 64 | single | 8.326 | 8.517 | 8.510 | -2.21% |
| Yes | 64 | split | 8.218 | 8.407 | 8.573 | -4.31% |

A separate PHP-FPM run used one long-lived worker per build. Each request compiled a fresh builder, timed the first dump and checked its digest. The table gives median elapsed microseconds over 105 requests per build and case after one warmup.

| Preload | Service count | Cache | PHP µs | Previous µs | Current µs | Elapsed saved vs PHP |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| Off | 4 | single | 143.83 | 153.71 | 156.21 | -8.60% |
| Off | 4 | split | 174.71 | 183.83 | 186.83 | -6.94% |
| Off | 64 | single | 757.79 | 683.25 | 666.79 | 12.01% |
| Off | 64 | split | 864.00 | 776.58 | 767.29 | 11.19% |
| On | 4 | single | 136.83 | 145.83 | 146.38 | -6.97% |
| On | 4 | split | 179.96 | 190.04 | 188.92 | -4.98% |
| On | 64 | single | 749.46 | 677.92 | 660.33 | 11.89% |
| On | 64 | split | 842.79 | 770.54 | 745.88 | 11.50% |

On PHP-FPM the first dump took 4.98% to 8.60% longer with four services and saved 11.19% to 12.01% with 64 services compared with pinned PHP. Fresh CLI processes including class loading took 2.21% to 6.85% longer.

The ten expression cases saved 54.67% to 67.37% in elapsed time against pinned PHP and saved 28.83% to 69.78% in CPU time against the previous revision across both preload modes. Repeated whole-container dumps saved 8.09% to 19.93% in elapsed time against pinned PHP. For the synthetic tenant workload, generation saved 20.87% to 25.39% against pinned PHP and saved 10.21% to 15.04% against the previous revision.

A separate CLI run timed the class load and the following dump independently in 31 new processes per layout and build with four public services. Each row shows medians in microseconds. All generated cache digests matched. The previous source row uses the new extension with the preceding PhpDumper. The disabled row uses the current code with only `symfony_rust_instance_expression` disabled.

| Layout | Build | Class load µs | First dump µs |
| --- | --- | ---: | ---: |
| single | Pinned PHP | 5462.21 | 1551.33 |
| single | Previous revision | 5832.96 | 1574.00 |
| single | Previous source | 5922.08 | 1555.62 |
| single | Disabled | 5911.83 | 1566.75 |
| single | Current | 5998.38 | 1554.62 |
| split | Pinned PHP | 5466.79 | 1601.58 |
| split | Previous revision | 5955.25 | 1637.96 |
| split | Previous source | 5941.33 | 1652.12 |
| split | Disabled | 5897.54 | 1596.08 |
| split | Current | 5999.62 | 1675.96 |

Compiling the PHP source contributes to the cost in a fresh CLI process. The first dump of a small container remains an open performance issue.

### Cached application after native instance expressions

The storefront ran 21 alternating rounds of 35 batches with 18 requests per batch, Doctrine ORM, SQLite and Twig.
Response digests and persisted data matched the reference. Times are medians in milliseconds per batch.

| Preload | PHP CPU ms | Current CPU ms | PHP elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: |
| Off | 1.648 | 1.502 | 1.655 | 1.504 |
| On | 1.640 | 1.527 | 1.645 | 1.534 |

These requests reuse the compiled container. The comparison measures the whole extension. Full component performance and FrameworkBundle integration remain open.

## Constructor arguments

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) renders arguments for constructors, factories and method calls. [Rust](src/dependency_injection/constructor_arguments.rs) emits positional values and named arguments in iteration order. Integer keys stay positional even when they are sparse. The PHP caller keeps the last value for the special `current` factory. Zend supplies the exact spelling of floating-point values at the active `serialize_precision`.

The native path can reuse an exported string when there is no interpolation or directory substitution. It can also read a reserved variable, resolve an ordinary service reference or reuse a cached class literal for a shared dependency with an empty constructor. It reads the live maps on every call. The result contains only strings. The extension holds no service or argument after it returns.

PHP can replace a nested array with a reference to a container parameter. For a nonempty array, the bridge checks a frozen parameter bag of at most 256 slots. If any parameter could have the same length, PHP performs the original strict comparison. A reference, a custom getter, an uncached export or a missing method name can also require the original loop. The entire list goes back to PHP in those cases. This preserves the order of callbacks, exceptions and cache writes. The native walk stops after 4,096 values, 32 levels of nesting or 1 MiB of generated text.

The first eligible batch for each group of namespace calls runs through PHP. The caller records the group only after that batch finishes. This preserves functions defined in the dumper namespace before first use, and the bindings PHP keeps if a function appears later.

### Constructor argument checks

[Eight boundary tests](tests/ConstructorArgumentsTest.php) add 23 assertions for keys, precision, parameter substitution, alias changes, factories, setters, callbacks and exceptions. The [direct check](integration/di-constructor-arguments.php) alternates native and custom references over 512 calls. The [controller check](integration/di-constructor-arguments-controller.php) injects a catalog, a synthetic tenant and a fresh order line, then calls a setter. Both cache formats serve ten pairs of requests with resets. PHP and Rust each generate and consume the caches. All eight files matched the pinned source byte for byte on release and debug PHP, with and without preload.

A separate build appended an extra digit to ordinary integer arguments. It failed three original tests and one new test. Both controller cache checks rejected it during generation. The unchanged DependencyInjection suite matched all 2,247 cases and 4,974 assertions, including the same ten skips. Config, HttpKernel and lifecycle comparisons matched 783, 2,806 and 517 cases respectively. All 8,825 protected files remained unchanged.

Local comparisons covered 9,600 generated cases, twelve sequences of namespace overrides, 24 JIT configurations and 19,200 cases per reused PHP-FPM worker. The workers also checked 24 cycles with and without exceptions. All 344 Rust tests passed along with formatting, Clippy, documentation and dependency checks. PHPStan reported the same 22 diagnostics as the preceding revision and 23 on pinned PHP.

### Constructor argument measurements

After building the release extension, run the [benchmark](benchmarks/di-constructor-arguments.php) with

```sh
python3 rust/tools/benchmark-json-controller.py --container-constructor-arguments --rounds 21 --iterations 1024 --extension rust/target/release/libsymfony_rust.dylib
```

The first thirteen rows measure complete expressions or setter calls after three warmups. Each case checks the expected source and confirms the extension accepts the input. The next eight rows generate whole containers with public services. The last four include a nested ArrayObject and a shared catalog.

The table reports medians over 21 rounds. User CPU measurements rotate pinned PHP, revision `52c77aae35` and this build. The first three numeric columns omit preload. The elapsed column uses a separate comparison against pinned PHP without preload. Positive percentages indicate time saved against pinned PHP.

| Case | PHP µs | Previous µs | Current µs | CPU saved | CPU saved with preload | Elapsed saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| integer | 0.938 | 0.891 | 0.817 | 12.91% | 12.83% | 13.70% |
| float | 1.059 | 1.011 | 0.966 | 8.76% | 8.49% | 8.44% |
| scalar | 2.214 | 2.163 | 1.047 | 52.69% | 52.45% | 52.56% |
| text | 2.015 | 1.962 | 0.957 | 52.53% | 52.67% | 52.60% |
| named | 1.920 | 1.881 | 1.006 | 47.62% | 47.75% | 48.06% |
| sparse | 1.601 | 1.553 | 0.946 | 40.92% | 41.05% | 41.33% |
| list | 2.525 | 2.472 | 1.021 | 59.59% | 59.51% | 59.45% |
| map | 3.379 | 3.324 | 1.156 | 65.79% | 65.92% | 65.92% |
| alias | 2.338 | 2.037 | 1.098 | 53.04% | 52.96% | 53.00% |
| mixed | 2.212 | 1.775 | 1.115 | 49.59% | 49.49% | 49.63% |
| current | 0.915 | 0.915 | 0.710 | 22.40% | 22.38% | 22.67% |
| factory | 1.794 | 1.754 | 1.030 | 42.58% | 42.47% | 42.36% |
| setter | 1.544 | 1.547 | 0.906 | 41.29% | 41.52% | 41.21% |
| single 1 | 19.215 | 16.344 | 16.320 | 15.06% | 16.78% | 17.39% |
| split 1 | 31.902 | 29.762 | 29.883 | 6.33% | 9.46% | 6.28% |
| single 4 | 55.625 | 47.625 | 48.547 | 12.72% | 13.68% | 11.44% |
| split 4 | 74.328 | 65.594 | 68.219 | 8.22% | 13.38% | 8.05% |
| single 64 | 672.000 | 586.750 | 574.000 | 14.58% | 13.88% | 14.63% |
| split 64 | 759.500 | 672.250 | 659.750 | 13.13% | 13.03% | 15.11% |
| single 256 | 2662.000 | 2317.333 | 2259.667 | 15.11% | 15.63% | 14.38% |
| split 256 | 2953.333 | 2614.333 | 2563.333 | 13.21% | 14.77% | 13.43% |
| nested single 4 | 110.344 | 95.766 | 95.375 | 13.57% | 12.96% | 17.18% |
| nested split 4 | 131.953 | 118.141 | 117.422 | 11.01% | 10.01% | 10.43% |
| nested single 64 | 1354.250 | 1177.250 | 1185.250 | 12.48% | 12.43% | 11.87% |
| nested split 64 | 1440.250 | 1276.000 | 1283.750 | 10.87% | 11.28% | 11.34% |

### Controller arguments with a synthetic tenant

A separate run generated a complete container with four or 64 public ArrayObject services. Each received a list with an integer, a boolean, a shared catalog with a currency property, a synthetic tenant and a non-shared order line with a quantity property. The timer covered construction of the dumper and generation after an untimed first dump, with CLI OPcache enabled and no preload. Each of 21 rotating rounds included 256 dumps with four additional services or 16 with 64. The three builds produced identical code in both layouts. Times are medians in microseconds.

| Services | Layout | PHP CPU | Previous CPU | Current CPU | PHP elapsed | Previous elapsed | Current elapsed | Elapsed saved vs PHP |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 4 | single | 126.39 | 104.25 | 109.19 | 127.66 | 105.20 | 110.43 | 13.50% |
| 4 | split | 149.31 | 127.00 | 131.47 | 153.66 | 130.99 | 136.25 | 11.33% |
| 64 | single | 1360.19 | 1139.44 | 1200.94 | 1372.37 | 1149.34 | 1213.02 | 11.61% |
| 64 | split | 1457.25 | 1217.12 | 1294.50 | 1476.02 | 1237.33 | 1315.72 | 10.86% |

This workload took 10.86% to 13.50% less elapsed time than pinned PHP and 4.01% to 6.34% more than the preceding revision. The [following revision](#instance-generation-with-a-synthetic-tenant) reuses variables for inlined definitions and recovers that difference.

### First dump with constructor arguments

These runs use the public definitions from the class literal benchmark. Fresh CLI processes compiled the builder before starting the timer. Each process constructed a new dumper, called it once and compared a digest of the complete generated code with pinned PHP. All digests agreed.
The first series loaded PhpDumper in advance across all three builds. The second included the first class load through the same loader for all three builds.
Each cell is a median elapsed time in milliseconds over 21 processes, with CLI OPcache enabled and no preload.

| Class load timed | Service count | Cache | PHP ms | Previous ms | Current ms | Elapsed saved vs PHP |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| No | 4 | single | 1.564 | 1.516 | 1.529 | 2.28% |
| No | 4 | split | 1.584 | 1.531 | 1.629 | -2.86% |
| No | 64 | single | 2.151 | 2.065 | 2.094 | 2.63% |
| No | 64 | split | 2.480 | 2.276 | 2.231 | 10.06% |
| Yes | 4 | single | 7.049 | 7.512 | 7.422 | -5.30% |
| Yes | 4 | split | 10.604 | 9.290 | 11.740 | -10.71% |
| Yes | 64 | single | 8.285 | 8.491 | 8.720 | -5.25% |
| Yes | 64 | split | 7.968 | 8.380 | 8.411 | -5.56% |

A separate PHP-FPM run used one long-lived worker per build. Each request compiled a fresh builder, timed the first dump and checked its digest. The table gives median elapsed microseconds over 105 requests per build and case after one warmup.

| Preload | Service count | Cache | PHP µs | Previous µs | Current µs | Elapsed saved vs PHP |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| Off | 4 | single | 169.38 | 191.67 | 190.79 | -12.64% |
| Off | 4 | split | 218.54 | 230.17 | 233.83 | -7.00% |
| Off | 64 | single | 818.08 | 738.12 | 746.17 | 8.79% |
| Off | 64 | split | 938.04 | 856.67 | 846.46 | 9.76% |
| On | 4 | single | 157.79 | 172.08 | 180.33 | -14.29% |
| On | 4 | split | 199.75 | 208.62 | 219.96 | -10.12% |
| On | 64 | single | 803.54 | 729.71 | 724.88 | 9.79% |
| On | 64 | split | 928.46 | 848.62 | 849.46 | 8.51% |

On PHP-FPM, the first dump with four services took 7.00% to 14.29% longer than pinned PHP. With 64 services the first dump saved 8.51% to 9.79%. CLI processes including class loading took 5.25% to 10.71% longer. With the class already loaded and four services, CLI saved 2.28% for one file and took 2.86% longer for separate files.

The thirteen argument cases saved 8.44% to 65.92% elapsed time. Repeated complete dumps saved 6.28% to 17.39% against pinned PHP. The previous revision used less CPU on several small workloads. Among the public service cases, the largest such difference was the four-service split cache without preload, where the current version used 4.00% more CPU. With 64 or 256 public services the current build used less CPU than the preceding revision in both layouts and both preload modes.

A separate CLI run timed the class load and the following dump independently in 31 new processes per layout and build with four public services. Each row shows medians in microseconds. All generated cache digests matched. The previous source row uses the new extension with the preceding PhpDumper. The disabled row uses the current code with only `symfony_rust_constructor_arguments` disabled.

| Layout | Build | Class load µs | First dump µs |
| --- | --- | ---: | ---: |
| single | Pinned PHP | 5576.12 | 1573.75 |
| single | Previous revision | 6065.88 | 1615.38 |
| single | Previous source | 5993.67 | 1609.96 |
| single | Disabled | 6052.46 | 1666.96 |
| single | Current | 6041.38 | 1734.21 |
| split | Pinned PHP | 5422.04 | 1616.12 |
| split | Previous revision | 5941.12 | 1688.79 |
| split | Previous source | 5865.21 | 1647.96 |
| split | Disabled | 5909.58 | 1592.04 |
| split | Current | 5955.38 | 1617.71 |

Compiling the PHP source contributes to the cost in a fresh CLI process. The first dump of a small container remains an open performance issue.

### Cached application after native constructor arguments

The storefront ran 21 alternating rounds of 35 batches with 18 requests per batch, Doctrine ORM, SQLite and Twig.
Response digests and persisted data matched the reference. Times are medians in milliseconds per batch.

| Preload | PHP CPU ms | Current CPU ms | PHP elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: |
| Off | 1.659 | 1.528 | 1.667 | 1.534 |
| On | 1.698 | 1.555 | 1.705 | 1.561 |

These requests reuse the compiled container. The comparison measures the whole extension. Full component performance and FrameworkBundle integration remain open.

## Service call expressions

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) writes references into service factories. [Rust](src/dependency_injection/service_calls.rs) follows ordinary aliases and distinguishes absent, synthetic, uninitialized and factory-backed services. A missing optional service can use the nullable lookup. A synthetic service keeps the exact invalid-reference mode, even when it equals the uninitialized mode. Public and private shared services read different arrays. Non-shared factories check for a runtime override before loading generated code.

The native path uses only method names already reserved by the dumper. It chooses a file or a method from the layout, hot tag and deprecation state. The container itself returns a flag so PHP can reuse the literal expression without allocating a new string. An inline definition can go back to PHP with its final ID, avoiding a second alias walk. PHP owns constructor generation, name reservations, custom methods, lazy objects and calls that can invoke user functions. It binds the first ordinary export at the original call site. Newlines and null bytes in exported IDs also go through PHP.

### Service call checks

[Eight additional tests](tests/ServiceCallsTest.php) exercise visibility, alias reassignment, method reservations, optional references, file loading, deprecation, callbacks and binary IDs. [Direct checks](integration/di-service-calls.php) verify native results and alternate service layouts for 512 iterations. Reversing the shared storage selection in an isolated build caused 14 failures and two errors in the original DI suite, seven additional failures and rejection of the controller cache.

The [controller application](integration/di-service-calls-controller.php) installs a new synthetic tenant after each reset. Two controllers share a configured catalog and receive separate order lines. All eight files matched byte for byte across pinned PHP, fallback PHP and Rust, with preload off and on, using PHP 8.5.6 and a debug build of PHP 8.5.14 on macOS ARM64. Both cache layouts moved between runtimes and served 20 requests across ten resets.

CLI comparisons covered 9,600 cases including exceptions and method reservations. The same results held at 12 tracing JIT thresholds with preload off and on. Twelve sequences installed namespace overrides at different points in the export process. A reused PHP-FPM worker handled 19,200 cases per mode with 24 checks for cyclic garbage after successful and failed calls.

The original DI suite matched 2,247 cases and 4,974 assertions with ten unchanged skips. Config, HttpKernel and lifecycle comparisons matched 783, 2,806 and 509 cases. All 8,825 protected files stayed unchanged. Rust passed 338 tests, formatting, Clippy, documentation and dependency checks. PHPStan reported 22 diagnostics on the dumper against 23 on pinned PHP.

### Service call measurements

After building the release extension, run the [benchmark](benchmarks/di-service-calls.php) with

```sh
python3 rust/tools/benchmark-json-controller.py --container-service-calls --rounds 21 --iterations 1024 --extension rust/target/release/libsymfony_rust.dylib
```

The first ten rows measure complete service expressions with the expected source checked before and after timing. The next eight rows use the public definitions from the [class literal measurements](#class-literal-measurements). The last four include a nested ArrayObject and a shared catalog. Each layout compares the last dump with the first.

Times are medians over 21 rounds. User CPU runs rotate pinned PHP, revision `f82beadb73` and this build. The first three numeric columns omit preload. Elapsed time comes from a separate two-backend run without preload. Percentages compare with pinned PHP.

| Case | PHP µs | Previous µs | Current µs | CPU saved | CPU saved with preload | Elapsed saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| container | 0.059 | 0.059 | 0.047 | 20.00% | 20.83% | 20.96% |
| missing | 0.385 | 0.386 | 0.186 | 51.74% | 51.68% | 51.86% |
| optional | 0.427 | 0.426 | 0.188 | 56.14% | 55.92% | 55.46% |
| uninitialized | 0.401 | 0.395 | 0.184 | 54.02% | 54.12% | 54.18% |
| synthetic | 0.541 | 0.535 | 0.218 | 59.73% | 59.71% | 59.02% |
| inline | 1.319 | 1.097 | 1.072 | 18.73% | 19.88% | 20.07% |
| alias | 1.425 | 1.201 | 1.123 | 21.22% | 22.10% | 22.19% |
| method | 0.711 | 0.646 | 0.215 | 69.74% | 69.67% | 69.55% |
| file | 0.773 | 0.709 | 0.221 | 71.35% | 71.15% | 71.24% |
| fresh | 0.667 | 0.609 | 0.219 | 67.22% | 66.96% | 67.15% |
| single 1 | 19.008 | 16.207 | 16.164 | 14.96% | 13.19% | 16.11% |
| split 1 | 31.684 | 29.086 | 29.207 | 7.82% | 5.50% | 6.56% |
| single 4 | 54.438 | 47.453 | 47.438 | 12.86% | 12.25% | 12.85% |
| split 4 | 73.516 | 64.906 | 65.281 | 11.20% | 11.08% | 10.70% |
| single 64 | 688.500 | 577.250 | 577.250 | 16.16% | 12.82% | 14.94% |
| split 64 | 756.000 | 662.750 | 662.750 | 12.33% | 12.00% | 13.04% |
| single 256 | 2654.667 | 2271.667 | 2283.000 | 14.00% | 13.70% | 13.58% |
| split 256 | 2908.333 | 2550.000 | 2573.667 | 11.51% | 11.32% | 10.50% |
| nested single 4 | 108.766 | 93.562 | 93.625 | 13.92% | 18.51% | 15.96% |
| nested split 4 | 130.578 | 114.188 | 116.281 | 10.95% | 14.03% | 12.90% |
| nested single 64 | 1334.500 | 1159.000 | 1186.750 | 11.07% | 12.89% | 12.74% |
| nested split 64 | 1422.500 | 1234.750 | 1248.750 | 12.21% | 12.01% | 12.12% |

### Repeated dumps with a synthetic tenant

A separate run generated a complete container with four or 64 public ArrayObject services. Each took its name, a shared catalog with a currency property, a synthetic tenant and a non-shared order line with a quantity property. The timer covered construction of the dumper and generation after an untimed first dump, with CLI OPcache enabled and no preload. Each of 21 rotating rounds included 256 dumps with four additional services or 16 with 64. The three builds produced identical code in both layouts. Times are medians in microseconds.

| Services | Layout | PHP CPU | Previous CPU | Current CPU | PHP elapsed | Previous elapsed | Current elapsed | Elapsed saved vs PHP |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 4 | single | 129.43 | 108.60 | 106.11 | 130.86 | 109.03 | 107.10 | 18.16% |
| 4 | split | 153.06 | 132.60 | 129.79 | 157.48 | 136.79 | 134.78 | 14.42% |
| 64 | single | 1387.12 | 1188.75 | 1152.50 | 1400.27 | 1193.14 | 1157.02 | 17.37% |
| 64 | split | 1477.06 | 1283.12 | 1257.56 | 1493.43 | 1292.74 | 1281.77 | 14.17% |

### First dump with service calls

These runs use the public definitions from the class literal benchmark. Fresh CLI processes compiled the builder before starting the timer. Each process constructed a new dumper, called it once and compared a digest of the complete generated code with pinned PHP. All digests agreed.
The first series loaded PhpDumper in advance across all three builds. The second included the first class load through the same loader for all three builds.
Each cell is a median elapsed time in milliseconds over 21 processes, with CLI OPcache enabled and no preload.

| Class load timed | Service count | Cache | PHP ms | Previous ms | Current ms | Elapsed saved vs PHP |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| No | 4 | single | 1.534 | 1.506 | 1.527 | 0.44% |
| No | 4 | split | 1.573 | 1.562 | 1.629 | -3.57% |
| No | 64 | single | 2.183 | 2.164 | 2.172 | 0.48% |
| No | 64 | split | 2.398 | 2.267 | 2.301 | 4.02% |
| Yes | 4 | single | 7.084 | 7.476 | 7.599 | -7.26% |
| Yes | 4 | split | 7.378 | 7.635 | 7.527 | -2.02% |
| Yes | 64 | single | 7.614 | 8.143 | 7.980 | -4.81% |
| Yes | 64 | split | 7.693 | 8.207 | 8.113 | -5.45% |

A separate PHP-FPM run used one long-lived worker per build. Each request compiled a fresh builder, timed the first dump and checked its digest. The table gives median elapsed microseconds over 105 requests per build and case after one warmup.

| Preload | Service count | Cache | PHP µs | Previous µs | Current µs | Elapsed saved vs PHP |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| Off | 4 | single | 152.46 | 163.00 | 159.25 | -4.45% |
| Off | 4 | split | 184.67 | 193.46 | 192.00 | -3.97% |
| Off | 64 | single | 778.96 | 713.33 | 717.75 | 7.86% |
| Off | 64 | split | 885.17 | 810.29 | 803.17 | 9.26% |
| On | 4 | single | 146.00 | 155.88 | 157.08 | -7.59% |
| On | 4 | split | 177.25 | 185.42 | 182.75 | -3.10% |
| On | 64 | single | 781.67 | 709.71 | 707.96 | 9.43% |
| On | 64 | split | 881.33 | 806.62 | 805.25 | 8.63% |

With four services the first PHP-FPM dump took 3.10% to 7.59% longer than pinned PHP. With 64 services it saved 7.86% to 9.43%. CLI processes including class loading took 2.02% to 7.26% longer than pinned PHP. Nested dumps saved 12.12% to 15.96% elapsed time against PHP, though CPU time without preload rose by up to 2.39% compared with the preceding extension. For that case, the paired difference across the middle half of the 21 rounds ranged from a 0.31% decrease to a 4.79% increase.

A separate CLI run timed the class load and the following dump independently in 31 new processes per layout and build with four public services. Each row shows medians in microseconds. All generated cache digests matched. The previous source row uses the new extension with the preceding PhpDumper. The disabled row uses the current code with only `symfony_rust_service_call` disabled.

| Layout | Build | Class load µs | First dump µs |
| --- | --- | ---: | ---: |
| single | Pinned PHP | 5507.67 | 1530.62 |
| single | Previous revision | 5852.54 | 1534.12 |
| single | Previous source | 5936.29 | 1546.04 |
| single | Disabled | 5951.54 | 1567.67 |
| single | Current | 5903.21 | 1573.33 |
| split | Pinned PHP | 5420.71 | 1549.62 |
| split | Previous revision | 5774.29 | 1578.62 |
| split | Previous source | 5816.29 | 1597.33 |
| split | Disabled | 5838.04 | 1564.33 |
| split | Current | 5864.12 | 1604.75 |

The CLI measurements include the cost of compiling the dumper source on first use. The same workload shows a consistent improvement with repeated dumps. The time for a single fresh process remains an open performance issue.

### Cached application after native service calls

The storefront ran 21 alternating rounds of 35 batches with 18 requests per batch, Doctrine ORM, SQLite and Twig.
Response digests and persisted data matched the reference. Times are medians in milliseconds per batch.

| Preload | PHP CPU ms | Current CPU ms | PHP elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: |
| Off | 1.604 | 1.463 | 1.609 | 1.466 |
| On | 1.617 | 1.482 | 1.630 | 1.487 |

These requests reuse the compiled container. The comparison measures the whole extension. Full component performance and FrameworkBundle integration remain open.

## Inline variables

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) generates a temporary variable when a service needs the same shared dependency several times. [Rust](src/dependency_injection/inline_variables.rs) checks the resolved ID, reference count, sharing and existing variables. It can skip the container itself, reserved variables, non-shared services and ordinary references used once. For a repeated shared target it returns the ID and the invalid-reference behavior. PHP chooses the variable name and emits the assignment.

Rust walks nested arguments in order. It can discard redundant references only up to the first object that might run PHP code. After that it keeps every object and repeats the decision at the point of use. A getter can change sharing or redirect a later alias. The bridge borrows the current call map even when the preceding traversal passed that array by reference. Zend owns all returned objects.

PHP handles self-references, circular construction, custom methods and lazy objects. Observers, sparse arrays, PHP references in the arguments, depths above 32 or more than 4,096 values including the root also return control to PHP.

### Inline variable checks

[Eight additional tests](tests/InlineVariablesTest.php) cover alias order, non-shared dependencies, numeric keys, optional dependencies, exceptions, live argument changes and array layouts. Forcing repeated dependencies to skip assignment in an isolated extension failed 11 original tests and seven new tests. The [controller check](integration/di-inline-variables-controller.php) rejected the resulting cache.

The list and detail controllers share a catalog and a tax service. Every order line has its own instance. The check moves both cache layouts between runtimes and serves 20 requests with ten resets. All nine generated files were identical across pinned PHP, fallback PHP and Rust, with preload off and on, using PHP 8.5.6 and a debug build of PHP 8.5.14 on macOS ARM64.

Combining native selection and the emission loop in one method triggered a tracing JIT crash during development on PHP 8.5.6. The loop now runs in a separate private method. All 9,600 generated graphs matched pinned PHP at 12 JIT thresholds with and without preload. [Direct checks](integration/di-inline-variables.php) exercise both paths across 512 iterations. Separate CLI comparisons also covered 12 sequences of changes made by getters. A reused PHP-FPM worker handled 19,200 graphs per mode with 24 checks for cyclic garbage.

The original DI suite matched 2,247 cases and 4,974 assertions with ten unchanged skips. Config, HttpKernel and lifecycle comparisons matched 783, 2,806 and 501 cases. All 8,825 protected files stayed unchanged. Rust passed 334 tests, formatting, Clippy, documentation and dependency checks. Both Linux preload jobs passed after the preceding revision bound the first call to `min` before later overrides could change it.

### Inline variable measurements

After building the release extension, run the [benchmark](benchmarks/di-inline-variables.php) with

```sh
python3 rust/tools/benchmark-json-controller.py --container-inline-variables --rounds 21 --iterations 1024 --extension rust/target/release/libsymfony_rust.dylib
```

The first nine rows measure variable selection and emission. The repeat and mixed cases reset the variable counter and reservations inside the timed loop. The many case repeats one alias 16 times with a fixed single-use count to measure the scan. The next eight rows use the public definitions from the [class literal measurements](#class-literal-measurements). The last four include a nested ArrayObject and a shared catalog. Each layout compares the last dump with the first.

Times are medians over 21 rounds. User CPU runs rotate pinned PHP, revision `504b688b0b` and this build. The first three numeric columns omit preload. Elapsed time comes from a separate two-backend run without preload. Percentages compare with pinned PHP.

| Case | PHP µs | Previous µs | Current µs | CPU saved | CPU saved with preload | Elapsed saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| empty | 0.095 | 0.095 | 0.059 | 37.74% | 38.73% | 36.74% |
| scalar | 0.141 | 0.141 | 0.069 | 50.78% | 51.59% | 49.57% |
| list | 0.335 | 0.333 | 0.091 | 72.89% | 72.79% | 72.47% |
| once | 0.490 | 0.471 | 0.086 | 82.54% | 82.41% | 82.16% |
| fresh | 0.601 | 0.578 | 0.105 | 82.48% | 82.30% | 82.38% |
| container | 0.397 | 0.393 | 0.099 | 75.03% | 75.04% | 75.02% |
| repeat | 2.192 | 1.973 | 1.910 | 12.87% | 13.40% | 14.11% |
| mixed | 3.473 | 3.188 | 2.279 | 34.37% | 34.46% | 33.64% |
| many | 6.237 | 5.968 | 0.486 | 92.21% | 92.27% | 92.32% |
| single 1 | 18.852 | 16.055 | 16.035 | 14.94% | 14.64% | 13.15% |
| split 1 | 30.918 | 28.566 | 28.543 | 7.68% | 7.87% | 9.57% |
| single 4 | 54.688 | 47.656 | 47.484 | 13.17% | 12.74% | 12.32% |
| split 4 | 73.109 | 64.875 | 64.422 | 11.88% | 11.82% | 10.08% |
| single 64 | 670.250 | 579.750 | 578.750 | 13.65% | 13.47% | 11.50% |
| split 64 | 750.750 | 661.250 | 658.250 | 12.32% | 11.82% | 10.84% |
| single 256 | 2614.667 | 2264.000 | 2303.000 | 11.92% | 13.13% | 11.08% |
| split 256 | 2895.333 | 2563.667 | 2569.667 | 11.25% | 11.76% | 8.51% |
| nested single 4 | 107.297 | 92.656 | 91.625 | 14.61% | 15.22% | 14.72% |
| nested split 4 | 128.969 | 114.797 | 113.859 | 11.72% | 11.79% | 11.50% |
| nested single 64 | 1318.500 | 1162.250 | 1151.750 | 12.65% | 11.69% | 12.48% |
| nested split 64 | 1404.500 | 1246.250 | 1231.750 | 12.30% | 11.75% | 14.66% |

### First dump with inline variables

These runs use the public definitions from the class literal benchmark. Fresh CLI processes compiled the builder before starting the timer. Each process constructed a new dumper, called it once and compared a digest of the complete generated code with pinned PHP. All digests agreed.
The first series loaded PhpDumper in advance across all three builds. The second included the first class load through the same loader for all three builds.
Each cell is a median elapsed time in milliseconds over 21 processes, with CLI OPcache enabled and no preload.

| Class load timed | Service count | Cache | PHP ms | Previous ms | Current ms | Elapsed saved vs PHP |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| No | 4 | single | 1.526 | 1.497 | 1.548 | -1.44% |
| No | 4 | split | 1.613 | 1.579 | 1.626 | -0.82% |
| No | 64 | single | 2.194 | 2.104 | 2.146 | 2.20% |
| No | 64 | split | 2.275 | 2.269 | 2.274 | 0.06% |
| Yes | 4 | single | 7.093 | 7.600 | 7.519 | -6.01% |
| Yes | 4 | split | 7.085 | 7.467 | 7.396 | -4.38% |
| Yes | 64 | single | 7.789 | 7.941 | 8.056 | -3.43% |
| Yes | 64 | split | 7.781 | 8.087 | 8.045 | -3.40% |

A separate PHP-FPM run used one long-lived worker per build. Each request compiled a fresh builder, timed the first dump and checked its digest. The table gives median elapsed microseconds over 105 requests per build and case after one warmup.

| Preload | Service count | Cache | PHP µs | Previous µs | Current µs | Elapsed saved vs PHP |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| Off | 4 | single | 154.96 | 165.79 | 165.83 | -7.02% |
| Off | 4 | split | 187.46 | 198.54 | 196.67 | -4.91% |
| Off | 64 | single | 795.71 | 714.38 | 720.71 | 9.43% |
| Off | 64 | split | 892.79 | 820.12 | 817.92 | 8.39% |
| On | 4 | single | 151.54 | 159.08 | 158.00 | -4.26% |
| On | 4 | split | 177.92 | 186.04 | 186.38 | -4.75% |
| On | 64 | single | 781.46 | 711.00 | 714.38 | 8.58% |
| On | 64 | split | 890.33 | 812.17 | 805.62 | 9.51% |

With four services the first PHP-FPM dump took 4.26% to 7.02% longer than pinned PHP. With 64 services it saved 8.39% to 9.51%. All eight first dumps were within 1% of the previous revision. Repeated dumps of nested definitions saved 11.50% to 14.72% elapsed time against pinned PHP. For 256 public services CPU time increased by 1.72% in a single file and 0.23% across files compared with the previous revision without preload. CLI processes including class loading took 3.40% to 6.01% longer than pinned PHP.

A separate CLI run timed the class load and the following dump independently in 31 new processes per layout and build with four public services. Each row shows medians in microseconds. All generated cache digests matched. The previous source row uses the new extension with the preceding PhpDumper. The disabled row uses the current code with only `symfony_rust_inline_variables` disabled.

| Layout | Build | Class load µs | First dump µs |
| --- | --- | ---: | ---: |
| single | Pinned PHP | 5448.29 | 1505.33 |
| single | Previous revision | 5819.67 | 1550.29 |
| single | Previous source | 5745.79 | 1537.71 |
| single | Disabled | 5885.25 | 1549.58 |
| single | Current | 5863.96 | 1537.38 |
| split | Pinned PHP | 5482.17 | 1572.62 |
| split | Previous revision | 5824.71 | 1583.88 |
| split | Previous source | 5760.33 | 1578.88 |
| split | Disabled | 5837.38 | 1609.25 |
| split | Current | 5981.92 | 1630.12 |

The CLI measurements include the cost of compiling the dumper source on first use. The same workload shows a consistent improvement with repeated dumps. The time for a single fresh process remains an open performance issue.

### Cached application after inline variable selection

The storefront ran 21 alternating rounds of 35 batches with 18 requests per batch, Doctrine ORM, SQLite and Twig.
Response digests and persisted data matched the reference. Times are medians in milliseconds per batch.

| Preload | PHP CPU ms | Current CPU ms | PHP elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: |
| Off | 1.633 | 1.469 | 1.635 | 1.480 |
| On | 1.616 | 1.491 | 1.622 | 1.495 |

These requests reuse the compiled container. The comparison measures the whole extension. Full component performance and FrameworkBundle integration remain open.

## Inline definition traversal

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) needs the number of uses of each inline definition and the references it reaches before generating a service. [Rust](src/dependency_injection/inline_graph.rs) records definitions in first-visit order. It increments the count when the same object occurs again, including on a back edge. It never descends into an already visited definition.

The traversal visits constructor arguments and the factory first. At the root it then switches to the setup phase for properties, method calls and the configurator. Descendants keep the phase of the first path from the root. References follow aliases to their final byte string. The first occurrence sets the phase, later occurrences increase the count and keep the minimum invalid-reference behavior. Zend applies PHP array key conversion, including the difference between `0` and `00`.

The native branch accepts a single ordinary root with fresh storage. It borrows slots during traversal and returns results to PHP only after a complete walk. A root with no further entries needs no output arrays. PHP still owns the SplObjectStorage, existing partial results and user callbacks. The first duplicate reference binds the original namespace call to `min` in PHP. A custom function continues to run in PHP.

The traversal returns control to PHP on custom classes, lazy proxies, Closure factories, PHP references, observers, unsupported array layouts or uninitialized fields. The native walk stops beyond depth 32, 4,096 visited values, 64 distinct definitions or 64 distinct service IDs. These limits only select the implementation.

### Inline definition checks

[Eight additional tests](tests/InlineGraphTest.php) cover sharing, cycles, execution order, aliases, optional dependencies, exceptions, prefilled storage and larger graphs. [Direct checks](integration/di-inline-graph.php) exercise lazy objects, cyclic aliases and the timing of function overrides. Changing the first reference count from one to two in an isolated build broke 16 original tests and four new ones. The [controller application](integration/di-inline-graph-controller.php) also rejected the changed output.

The application uses a catalog inside an inline product and also injects it into a property of the detail controller. It checks object identity and generation across 20 requests and ten resets. All seven cache files matched byte for byte across pinned PHP, fallback PHP and Rust with preload off and on, both on PHP 8.5.6 and the PHP 8.5.14 debug build on macOS ARM64. Caches moved between runtimes.

CLI comparisons covered 9,600 generated graphs and 12 sequences of namespace overrides with both preload and tracing JIT settings. A reused PHP-FPM worker handled 19,200 graphs per mode and released 24 cyclic graphs across successful and failed traversals. The original DI suite matched 2,247 cases and 4,974 assertions with the same ten skips. Config, HttpKernel and lifecycle comparisons matched 783, 2,806 and 493 cases. All 8,825 protected files were unchanged. Rust passed 330 tests, formatting, Clippy, documentation and dependency checks.

### Inline definition measurements

After building the release extension, run the [benchmark](benchmarks/di-inline-graph.php) with

```sh
python3 rust/tools/benchmark-json-controller.py --container-inline-graph --rounds 21 --iterations 1024 --extension rust/target/release/libsymfony_rust.dylib
```

The first seven rows measure the walk including PHP storage and call maps. The next eight use the same public definitions as the [class literal measurements](#class-literal-measurements). The last four generate services with a nested ArrayObject and a shared catalog. Each layout compares the last dump with the first.

Times are medians over 21 rounds. User CPU runs rotate pinned PHP, revision `1b455d7f43` and this build. The first three numeric columns omit preload. Elapsed time comes from a separate two-backend run without preload. Percentages compare with pinned PHP.

| Case | PHP µs | Previous µs | Current µs | CPU saved | CPU saved with preload | Elapsed saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| empty | 0.620 | 0.625 | 0.196 | 68.35% | 68.54% | 68.70% |
| one | 1.023 | 1.019 | 0.388 | 62.06% | 62.05% | 61.99% |
| scalar | 0.817 | 0.814 | 0.217 | 73.45% | 73.34% | 73.66% |
| aliases | 1.187 | 1.184 | 0.442 | 62.77% | 62.45% | 64.51% |
| cycle | 0.677 | 0.677 | 0.315 | 53.43% | 53.63% | 54.15% |
| shared | 2.104 | 2.152 | 0.585 | 72.19% | 72.16% | 71.98% |
| many | 3.083 | 3.091 | 1.400 | 54.58% | 54.15% | 55.58% |
| single 1 | 20.754 | 17.629 | 16.855 | 18.78% | 14.25% | 15.82% |
| split 1 | 34.719 | 32.020 | 30.305 | 12.71% | 8.62% | 0.61% |
| single 4 | 61.344 | 51.734 | 49.562 | 19.21% | 7.09% | 11.11% |
| split 4 | 81.859 | 74.250 | 72.078 | 11.95% | 10.13% | 12.14% |
| single 64 | 696.750 | 667.000 | 602.250 | 13.56% | 14.95% | 10.18% |
| split 64 | 791.750 | 705.750 | 691.500 | 12.66% | 6.63% | 11.55% |
| single 256 | 2741.333 | 2557.667 | 2426.333 | 11.49% | 13.82% | 9.90% |
| split 256 | 3086.000 | 2829.000 | 2687.667 | 12.91% | 12.75% | 7.97% |
| nested single 4 | 109.047 | 104.406 | 98.672 | 9.51% | 10.96% | 17.92% |
| nested split 4 | 132.812 | 128.234 | 119.000 | 10.40% | 14.30% | 6.25% |
| nested single 64 | 1407.250 | 1315.500 | 1207.500 | 14.19% | 9.04% | 11.71% |
| nested split 64 | 1467.250 | 1409.500 | 1337.250 | 8.86% | 14.39% | 15.86% |

### First dump with inline definition traversal

These runs use the public definitions from the class literal benchmark. Fresh CLI processes compiled the builder before starting the timer. Each process constructed a new dumper, called it once and compared a digest of the complete generated code with pinned PHP. All digests agreed.
The first series loaded PhpDumper in advance across all three builds. The second included the first class load through the same loader for all three builds.
Each cell is a median elapsed time in milliseconds over 21 processes, with CLI OPcache enabled and no preload.

| Class load timed | Service count | Cache | PHP ms | Previous ms | Current ms | Elapsed saved vs PHP |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| No | 4 | single | 1.669 | 1.578 | 1.657 | 0.73% |
| No | 4 | split | 1.695 | 1.659 | 1.780 | -4.98% |
| No | 64 | single | 2.302 | 2.258 | 2.236 | 2.86% |
| No | 64 | split | 2.371 | 2.379 | 2.388 | -0.69% |
| Yes | 4 | single | 7.179 | 7.663 | 7.484 | -4.25% |
| Yes | 4 | split | 7.428 | 7.578 | 8.098 | -9.02% |
| Yes | 64 | single | 7.755 | 8.128 | 8.169 | -5.34% |
| Yes | 64 | split | 7.777 | 8.232 | 8.220 | -5.69% |

A separate PHP-FPM run used one long-lived worker per build. Each request compiled a fresh builder, timed the first dump and checked its digest. The table gives median elapsed microseconds over 105 requests per build and case after one warmup.

| Preload | Service count | Cache | PHP µs | Previous µs | Current µs | Elapsed saved vs PHP |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| Off | 4 | single | 159.12 | 173.62 | 167.92 | -5.53% |
| Off | 4 | split | 199.25 | 208.71 | 205.96 | -3.37% |
| Off | 64 | single | 812.75 | 767.75 | 731.88 | 9.95% |
| Off | 64 | split | 912.29 | 868.25 | 839.42 | 7.99% |
| On | 4 | single | 155.38 | 172.25 | 170.29 | -9.60% |
| On | 4 | split | 195.62 | 201.54 | 208.92 | -6.79% |
| On | 64 | single | 805.29 | 769.88 | 736.29 | 8.57% |
| On | 64 | split | 940.58 | 887.71 | 857.33 | 8.85% |

With four services the first PHP-FPM dump took 3.37% to 9.60% longer than pinned PHP. Three of these four cases improved over the previous revision. With 64 services all four cases improved, saving 7.99% to 9.95% over PHP and 3.32% to 4.67% over the previous revision. CLI timings including class loading rose by 4.25% to 9.02% compared with PHP.

A separate CLI run timed the class load and the following dump independently in 31 new processes per layout and build with four public services. Each row shows medians in microseconds. All generated cache digests matched. The previous source row uses the new extension with the preceding PhpDumper. The disabled row uses the current code with only `symfony_rust_inline_graph` disabled.

| Layout | Build | Class load µs | First dump µs |
| --- | --- | ---: | ---: |
| single | Pinned PHP | 5560.38 | 1560.75 |
| single | Previous revision | 5892.83 | 1562.12 |
| single | Previous source | 5897.58 | 1564.17 |
| single | Disabled | 6045.58 | 1572.17 |
| single | Current | 5919.50 | 1570.50 |
| split | Pinned PHP | 5759.92 | 1599.33 |
| split | Previous revision | 5924.17 | 1631.12 |
| split | Previous source | 5981.88 | 1616.46 |
| split | Disabled | 5908.75 | 1655.62 |
| split | Current | 6014.42 | 1676.79 |

The CLI measurements include the cost of compiling the dumper source on first use. The same workload shows a consistent improvement with repeated dumps. The time for a single fresh process remains an open performance issue.

### Cached application after inline definition traversal

The storefront ran 21 alternating rounds of 35 batches with 18 requests per batch, Doctrine ORM, SQLite and Twig.
Response digests and persisted data matched the reference. Times are medians in milliseconds per batch.

| Preload | PHP CPU ms | Current CPU ms | PHP elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: |
| Off | 1.768 | 1.588 | 1.824 | 1.646 |
| On | 1.685 | 1.583 | 1.699 | 1.613 |

These requests reuse the compiled container. The comparison measures the whole extension. Full component performance and FrameworkBundle integration remain open.

## Class literals

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) needs a fully qualified class name when it writes a direct constructor or a static factory call. The [Rust implementation](src/dependency_injection/literal_class.rs) reads the quoted PHP export as bytes. It removes one optional escaped root, checks the first and following bytes of each identifier separately and writes one namespace separator between segments. It accepts bytes from 0x7f through 0xff, including names that are not UTF-8.

PHP handles expressions containing a dollar sign. The first successful literal takes the original PHP path so that the function calls in the dumper namespace bind in order. The method checks once per request whether the four functions that would be skipped are builtins. An earlier override keeps subsequent calls in PHP. A later override follows PHP's existing function bindings. The saved boolean is local to the PHP method. Rust never retains PHP function pointers or strings.

The native branch declines input over 4,096 bytes, malformed names, an existing regular expression error, custom PCRE limits and observed execution. PHP then handles diagnostics and the original pattern's final newline behavior. The length limit bounds the scan and allocation. It does not reject longer names in Symfony.

### Class literal checks

The [seven new tests](tests/LiteralClassTest.php) cover namespace roots, byte strings, expressions, invalid names, the final newline rule, regular expression state and long names. [Direct checks](integration/di-literal-class.php) exercise the native return values and function overrides before or after the first successful literal. Separate checks covered disabling either new entry point.

The [controller application](integration/di-literal-class-controller.php) creates one controller directly and a second through a static PHP factory. It verifies the emitted calls, serves 20 requests and checks factory counts across ten resets. All six generated files matched byte for byte across pinned PHP, fallback PHP and the extension with both preload modes, on PHP 8.5.6 and the PHP 8.5.14 debug build on macOS ARM64. Each moved cache worked with both runtimes.

Changing the first namespace separator to an invalid prefix in an isolated build caused 59 failures and 46 errors in the original suite, five failures in the new tests and a rejected controller cache. With the correct implementation, 2,247 DI cases and 4,974 assertions matched with the same ten skips. Config, HttpKernel and lifecycle comparisons matched 783, 2,806 and 485 cases respectively. The Rust checks passed 327 tests, formatting, Clippy, documentation and dependency checks. The 8,825 protected files stayed unchanged.

CLI and debug comparisons checked 9,600 inputs and 12 sequences of function overrides with preload and tracing JIT combinations. Each reused PHP-FPM worker matched 19,200 inputs and released 24 cyclic object graphs after successful and failed exports.

### Class literal measurements

After building the release extension, run the [benchmark](benchmarks/di-literal-class.php) with

```sh
python3 rust/tools/benchmark-json-controller.py --container-literal-class --rounds 21 --iterations 1024 --extension rust/target/release/libsymfony_rust.dylib
```

The first six rows measure individual conversions with a warmed call site. Looking up four builtins on every call initially cost more than PHP for short names. Moving that check to the first successful export reduced the single-letter median from 193 to 75 ns in a nine-round development comparison. The fresh dumper runs below use a compiled builder. Public services rotate between a rooted standard class, a namespaced Parameter, a static DateTimeImmutable factory and a rooted Parameter. The benchmark checks the number of emitted calls and compares the final dump to the first in each layout.

Times are medians over 21 rounds. User CPU runs rotate pinned PHP, revision `e45716a837` and this build. The first three numeric columns omit preload. Elapsed time comes from a separate two-backend run without preload. Percentages compare with pinned PHP.

| Case | PHP µs | Previous µs | Current µs | CPU saved | CPU saved with preload | Elapsed saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| short | 0.124 | 0.123 | 0.076 | 38.86% | 39.02% | 38.57% |
| plain | 0.137 | 0.138 | 0.084 | 38.50% | 37.94% | 38.10% |
| root | 0.155 | 0.155 | 0.085 | 45.14% | 45.82% | 45.93% |
| class | 0.204 | 0.204 | 0.111 | 45.71% | 46.41% | 46.30% |
| binary | 0.166 | 0.167 | 0.086 | 48.09% | 48.45% | 49.16% |
| long | 1.245 | 1.256 | 0.369 | 70.36% | 70.83% | 70.88% |
| single 1 | 18.719 | 16.738 | 16.883 | 9.81% | 13.05% | 12.50% |
| split 1 | 31.508 | 29.836 | 29.375 | 6.77% | 7.82% | 6.48% |
| single 4 | 55.203 | 51.234 | 49.391 | 10.53% | 11.63% | 8.69% |
| split 4 | 73.281 | 68.797 | 70.297 | 4.07% | 9.65% | 7.12% |
| single 64 | 673.500 | 613.000 | 620.250 | 7.91% | 8.96% | 8.54% |
| split 64 | 762.750 | 713.750 | 706.000 | 7.44% | 9.43% | 7.82% |
| single 256 | 2649.000 | 2426.333 | 2444.333 | 7.73% | 7.42% | 8.53% |
| split 256 | 2931.333 | 2755.667 | 2716.667 | 7.32% | 9.11% | 7.79% |

### First dump with class literals

Fresh CLI processes compiled the builder before starting the timer. Each process constructed a new dumper, called it once and compared a digest of the complete generated code with pinned PHP. All digests agreed.
The first series loaded PhpDumper in advance across all three builds. The second included the first class load through the same loader for all three builds.
Each cell is a median elapsed time in milliseconds over 21 processes, with CLI OPcache enabled and no preload.

| Class load timed | Service count | Cache | PHP ms | Previous ms | Current ms | Elapsed saved vs PHP |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| No | 4 | single | 1.628 | 1.568 | 1.649 | -1.29% |
| No | 4 | split | 1.718 | 1.713 | 1.700 | 1.05% |
| No | 64 | single | 2.330 | 2.231 | 2.220 | 4.74% |
| No | 64 | split | 2.410 | 2.293 | 2.426 | -0.68% |
| Yes | 4 | single | 7.205 | 7.581 | 7.537 | -4.62% |
| Yes | 4 | split | 7.013 | 7.750 | 7.624 | -8.71% |
| Yes | 64 | single | 8.023 | 8.205 | 8.330 | -3.83% |
| Yes | 64 | split | 8.284 | 8.666 | 8.649 | -4.41% |

A separate PHP-FPM run used one long-lived worker per build. Each request compiled a fresh builder, timed the first dump and checked its digest. The table gives median elapsed microseconds over 105 requests per build and case after one warmup.

| Preload | Service count | Cache | PHP µs | Previous µs | Current µs | Elapsed saved vs PHP |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| Off | 4 | single | 165.75 | 184.50 | 182.83 | -10.31% |
| Off | 4 | split | 197.92 | 206.33 | 206.67 | -4.42% |
| Off | 64 | single | 781.29 | 761.08 | 749.88 | 4.02% |
| Off | 64 | split | 881.79 | 844.29 | 854.42 | 3.10% |
| On | 4 | single | 153.04 | 164.29 | 160.88 | -5.12% |
| On | 4 | split | 184.33 | 192.50 | 198.92 | -7.91% |
| On | 64 | single | 776.00 | 744.38 | 748.62 | 3.53% |
| On | 64 | split | 888.33 | 839.25 | 838.88 | 5.57% |

The first PHP-FPM dump took 4.42% to 10.31% longer than pinned PHP with four services. With 64 services it saved 3.10% to 5.57%. CLI timings including the first class load rose by 3.83% to 8.71%. Both builds of the extension show this startup cost.

A separate CLI run timed the class load and the following dump independently in 31 new processes per layout and build with four public services. Each row shows medians in microseconds. All generated cache digests matched. The previous source row uses the new extension with the preceding PhpDumper. The disabled row uses the current code with only `symfony_rust_literal_class` disabled.

| Layout | Build | Class load µs | First dump µs |
| --- | --- | ---: | ---: |
| single | Pinned PHP | 5614.58 | 1606.04 |
| single | Previous revision | 5956.33 | 1612.29 |
| single | Previous source | 5866.83 | 1622.79 |
| single | Disabled | 6036.29 | 1625.17 |
| single | Current | 5832.17 | 1673.67 |
| split | Pinned PHP | 5543.58 | 1599.38 |
| split | Previous revision | 5843.75 | 1640.38 |
| split | Previous source | 5793.17 | 1608.17 |
| split | Disabled | 5778.58 | 1635.29 |
| split | Current | 5807.08 | 1599.62 |

The class load accounted for most of the cold CLI difference. The previous revision had a similar cost. Results for the first dump alone varied across layouts and processes. A faster conversion of an individual class name did not give a consistent improvement over the previous revision for full dumps.

### Cached application after class literal conversion

The storefront ran 21 alternating rounds of 35 batches with 18 requests per batch, Doctrine ORM, SQLite and Twig.
Response digests and persisted data matched the reference. Times are medians in milliseconds per batch.

| Preload | PHP CPU ms | Current CPU ms | PHP elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: |
| Off | 1.695 | 1.515 | 1.701 | 1.516 |
| On | 1.818 | 1.673 | 1.865 | 1.689 |

These requests reuse the compiled container. The comparison measures the whole extension. Full component performance and FrameworkBundle integration remain open.

## Private service construction

Two controllers can share a private service without calling a separate factory every time they resolve it. [PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) uses the [Rust decision](src/dependency_injection/trivial_instance.rs) when deciding whether to generate a method or file and when writing a service reference. Symfony still generates PHP code and owns the resulting objects.

The bridge borrows the fields of an initialized, exact Definition. It leaves lazy objects, subclasses, uninitialized fields, referenced fields and observed execution to PHP. Errors take precedence over construction options, without evaluating deferred messages. A synthetic service, file, method call, property, configurator, deprecation, lazy flag or factory prevents direct construction. The file name `0` has the same false value as in PHP.

Rust inspects at most three arguments and three entries per array. Empty values and Parameter objects are skipped. Nonempty nested arrays force a separate factory. The outer loop ignores argument names. The inner loop also compares the exports of array keys. Strings that need interpolation, string keys, service references, NaN and values requiring user code return to the original PHP loop. It resolves synthetic services and preserves callback order, boolean conversion warnings and exceptions.

A boolean answer needs no export. Integer zero and one signal the same decision after a numeric key or nonzero scalar used PHP's export path. The dumper binds the original `var_export` call once on that path. A namespaced replacement or unavailable builtin leaves the comparison in PHP. The extension never retains an argument or service between calls.

### Private service checks

The [boundary tests](tests/TrivialInstanceTest.php) added 12 cases and 43 assertions. The unmodified DI suite matched 2,247 cases and 4,974 assertions with the same ten skips. The Config and HttpKernel suites matched 783 and 2,806 cases. The combined lifecycle checks covered 478 cases with 3,275 assertions. All ran with and without preload. The Rust checks passed 324 tests, formatting, Clippy, documentation and dependency policy checks.

The [two controllers](integration/di-trivial-instance-controller.php) share a counter and price constructed directly at each use site. A third service needs a configuration method. Its factory must remain present. Both controllers see the same objects before reset. A weak reference confirms that reset releases the counter. All eight files matched byte for byte across pinned PHP, the PHP fallback and the extension on macOS ARM64 with PHP 8.5.6 and a PHP 8.5.14 debug build. The harness moved the cache and ran each combination of producer and consumer in both layouts, with 20 requests per combination.

Changing the native empty constructor decision in an isolated build caused 25 original DI failures and one new failure. The controller rejected that build before using the generated cache. No existing test, fixture or suite configuration changed.

[Export binding checks](integration/di-trivial-instance.php) covered custom functions declared before or after a decision. An additional comparison exercised 9,600 inputs with callback logs, warnings and results across CLI and debug builds, including preload and tracing JIT. Each reused PHP-FPM worker matched 19,200 inputs and collected the objects in 24 cyclic graphs, including exceptions.

### Private service measurements

After building the release extension, run the [benchmark](benchmarks/di-trivial-instance.php) with

```sh
python3 rust/tools/benchmark-json-controller.py --container-trivial-instance --rounds 21 --iterations 1024 --extension rust/target/release/libsymfony_rust.dylib
```

The first six rows time constructor decisions. Each full dump starts from a compiled builder with two public pages per private service. The constructor arguments alternate between three values including an array, no arguments, and two false values. Every fifth service needs a method call. Both layouts verify the generated calls and compare the final output with the first dump.

Times are medians over 21 rounds. The user CPU runs rotate pinned PHP, revision `858059ce85` and this build. The first three numeric columns omit preload. Elapsed time comes from a separate two-backend run without preload. Percentages compare with pinned PHP.

| Case | PHP µs | Previous µs | Current µs | CPU saved | CPU saved with preload | Elapsed saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| empty | 0.219 | 0.219 | 0.051 | 76.80% | 77.03% | 76.98% |
| setup | 0.094 | 0.093 | 0.051 | 46.07% | 45.57% | 45.41% |
| numeric | 1.175 | 1.179 | 0.098 | 91.67% | 91.68% | 91.79% |
| nested | 3.512 | 3.503 | 0.115 | 96.73% | 96.71% | 96.79% |
| limit | 0.203 | 0.204 | 0.051 | 74.94% | 74.78% | 74.87% |
| errors | 0.044 | 0.044 | 0.042 | 4.79% | 4.80% | 4.52% |
| single 1 | 82.047 | 78.328 | 56.500 | 31.14% | 30.29% | 30.63% |
| split 1 | 103.250 | 97.047 | 76.609 | 25.80% | 23.70% | 23.74% |
| single 4 | 237.156 | 223.219 | 182.406 | 23.09% | 22.17% | 21.88% |
| split 4 | 259.750 | 253.688 | 207.344 | 20.18% | 20.32% | 18.24% |
| single 64 | 3113.500 | 2985.000 | 2592.500 | 16.73% | 16.84% | 16.25% |
| split 64 | 3256.000 | 3120.500 | 2760.000 | 15.23% | 17.51% | 15.59% |
| single 256 | 12373.500 | 11907.500 | 10425.500 | 15.74% | 15.70% | 16.14% |
| split 256 | 13262.500 | 12635.000 | 11034.000 | 16.80% | 16.02% | 13.59% |

### First dump with shared private services

Fresh CLI processes compiled the builder before starting the timer. Each process constructed a new dumper, called it once and compared a digest of the complete generated code with pinned PHP. All digests agreed.
The first series loaded PhpDumper in advance across all three builds. The second included the first class load through the same loader for all three builds.
Each cell is a median elapsed time in milliseconds over 21 processes, with CLI OPcache enabled and no preload.

| Class load timed | Service count | Cache | PHP ms | Previous ms | Current ms | Elapsed saved vs PHP |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| No | 4 | single | 1.704 | 1.697 | 1.664 | 2.30% |
| No | 4 | split | 1.769 | 1.781 | 1.688 | 4.62% |
| No | 64 | single | 4.719 | 4.703 | 4.124 | 12.61% |
| No | 64 | split | 4.904 | 4.689 | 4.289 | 12.56% |
| Yes | 4 | single | 7.316 | 7.566 | 7.449 | -1.83% |
| Yes | 4 | split | 7.273 | 7.518 | 7.477 | -2.80% |
| Yes | 64 | single | 10.264 | 10.400 | 9.958 | 2.98% |
| Yes | 64 | split | 10.368 | 10.528 | 10.214 | 1.48% |

A separate PHP-FPM run used one long-lived worker per build. Each request compiled a fresh builder, timed the first dump and checked its digest. The table gives median elapsed microseconds over 105 requests per build and case after one warmup.

| Preload | Service count | Cache | PHP µs | Previous µs | Current µs | Elapsed saved vs PHP |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| Off | 4 | single | 346.79 | 355.62 | 309.71 | 10.69% |
| Off | 4 | split | 383.42 | 387.21 | 346.92 | 9.52% |
| Off | 64 | single | 3233.75 | 3107.00 | 2719.71 | 15.90% |
| Off | 64 | split | 3512.79 | 3333.42 | 2952.46 | 15.95% |
| On | 4 | single | 332.00 | 333.88 | 292.75 | 11.82% |
| On | 4 | split | 371.12 | 375.08 | 329.17 | 11.31% |
| On | 64 | single | 3389.38 | 3256.04 | 2794.96 | 17.54% |
| On | 64 | split | 3387.92 | 3212.38 | 2833.25 | 16.37% |

The first dump in each PHP-FPM request saved 9.52% to 17.54% compared with pinned PHP. For CLI with four services, the gain after loading PhpDumper turned into a 1.83% to 2.80% cost when loading the class was timed.

A separate CLI run timed the class load and the following dump independently in 31 new processes per layout and build with four private services. Each row shows medians in microseconds. All generated cache digests matched. The previous source row uses the new extension with the preceding PhpDumper. The disabled row uses the current code with only `symfony_rust_trivial_instance` disabled.

| Layout | Build | Class load µs | First dump µs |
| --- | --- | ---: | ---: |
| single | Pinned PHP | 5503.96 | 1723.00 |
| single | Previous revision | 5811.79 | 1722.38 |
| single | Previous source | 5803.12 | 1732.71 |
| single | Disabled | 5793.58 | 1759.88 |
| single | Current | 5871.04 | 1695.25 |
| split | Pinned PHP | 5521.33 | 1771.21 |
| split | Previous revision | 5678.33 | 1747.25 |
| split | Previous source | 5744.00 | 1749.58 |
| split | Disabled | 5721.58 | 1753.50 |
| split | Current | 5769.62 | 1721.00 |

The class load took longer even with the new helper disabled. With the class loaded, the current first dump was faster than both pinned PHP and the disabled variant in both layouts. The native implementation stops at the first errors flag and PHP binds its export call only once per request. Class loading remains a cost in fresh CLI processes.

### Cached application with private services

The storefront ran 21 alternating rounds of 35 batches with 18 requests per batch, Doctrine ORM, SQLite and Twig.
Response digests and persisted data matched the reference. Times are medians in milliseconds per batch.

| Preload | PHP CPU ms | Current CPU ms | PHP elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: |
| Off | 1.668 | 1.513 | 1.673 | 1.515 |
| On | 2.058 | 1.862 | 2.242 | 2.081 |

These requests reuse the compiled container. The comparison measures the whole extension. Full component performance and FrameworkBundle integration remain open.

## Synthetic and removed service IDs

A synthetic service is supplied by application code. The generated container must know which services still need a value after each reset. It must also distinguish a missing synthetic service from a private service that was removed or inlined during compilation.

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) asks [Rust](src/dependency_injection/service_ids.rs) to select synthetic IDs other than `service_container` in definition order. The [renderer](src/dependency_injection.rs) emits their rows with the same [PHP string quoting](src/dependency_injection/container_maps.rs) as the method, file and alias maps. The first visible row binds PHP's export functions.

Each call reads the builder's current removed IDs and definitions. The [Zend bridge](src/zend_bridge.c) uses copy-on-write for new private IDs and leaves the original array with its owner. Private definitions that start with a dot do not add an ID. A dot-prefixed ID already reported by the builder stays in the set. If an assignment would update a reference or discard an application object, PHP runs the original loop.

PHP still extracts the keys and sorts them. For a single file, Rust recognizes anonymous names using the same decimal prefix and seven-character suffix as `ContainerBuilder::ANONYMOUS_ID_REGEXP`. They are omitted from the inline method. The separate `removed-ids.php` file retains them. PHP still performs the first pattern match on a nonempty inline list so later namespace overrides observe the same binding.
Custom definitions, lazy objects, unusual exports, numeric keys and nonstandard regular expression settings can return control to PHP. A rejected table never commits a partial set of private IDs.

### Service ID checks

[Ten additional tests](tests/ServiceIdsTest.php) cover the implicit container, synthetic and public flags, PHP exports, callback order, duplicate entries, references and both cache layouts.
[Direct checks](integration/di-service-ids.php) verify lazy initialization, namespace binding, PCRE errors and the native return values.
The [controller](integration/di-service-ids-controller.php) rejects a replacement for a removed private service. It then serves 20 requests with a different injected context after each reset. The runner moves each cache before loading it and crosses both layouts with all four PHP and Rust producer and consumer combinations.

On macOS arm64, PHP 8.5.6 and PHP 8.5.14 debug matched all 2,247 original DependencyInjection outcomes with 4,974 assertions and ten unchanged skips. Reversing the exception for `service_container` in an isolated extension broke 73 original tests, three new tests and the controller cache check.
Six generated files matched byte for byte across pinned PHP, this branch with the extension disabled and the extension, with both preload settings on both PHP builds.
The CLI comparison covered 9,600 inputs and twelve override sequences across 24 combinations of backend, PHP build, preload and tracing JIT. Each reused PHP-FPM worker matched 19,200 cases with 24 collection checks.

### Service ID measurements

After building the release extension, run the [benchmark](benchmarks/di-service-ids.php) with

```sh
python3 rust/tools/benchmark-json-controller.py --container-service-ids --rounds 21 --iterations 1024 --extension rust/target/release/libsymfony_rust.dylib
```

Each workload has 1, 4, 64 or 256 definitions. The synthetic, private and inline cases invoke the respective generators through reflection. Every third definition is synthetic and every second definition is private, starting at index zero. The private case builds the removed set and generates the method that loads the separate file. The inline case also sorts and filters the IDs.
Single and split cases time a complete dump with a new dumper and an already compiled builder. Every third public service is synthetic. One unused private registration for every two public services supplies the removed IDs.

Times are medians over 21 rounds. The user CPU runs rotate pinned PHP, revision `964cefd47d` and this build. The first three numeric columns omit preload. Elapsed time comes from a separate two-backend run without preload. Percentages compare with pinned PHP.

| Case | PHP µs | Previous µs | Current µs | CPU saved | CPU saved with preload | Elapsed saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| synthetic 1 | 0.286 | 0.286 | 0.232 | 19.00% | 19.27% | 26.46% |
| private 1 | 0.209 | 0.207 | 0.202 | 3.10% | 2.23% | 1.85% |
| inline 1 | 0.869 | 0.849 | 0.833 | 4.13% | 2.45% | 3.86% |
| single 1 | 11.500 | 9.500 | 9.352 | 18.68% | 16.57% | 17.65% |
| split 1 | 23.727 | 21.922 | 20.711 | 12.71% | 6.84% | 9.01% |
| synthetic 4 | 0.595 | 0.593 | 0.307 | 48.40% | 48.80% | 48.56% |
| private 4 | 0.334 | 0.334 | 0.238 | 28.65% | 28.24% | 28.53% |
| inline 4 | 1.666 | 1.661 | 1.092 | 34.47% | 34.46% | 34.25% |
| single 4 | 32.289 | 31.117 | 30.891 | 4.33% | 9.47% | 9.74% |
| split 4 | 49.320 | 46.602 | 46.547 | 5.62% | 6.78% | 6.51% |
| synthetic 64 | 7.047 | 6.945 | 1.445 | 79.49% | 79.01% | 78.87% |
| private 64 | 3.352 | 3.344 | 1.289 | 61.54% | 61.59% | 63.19% |
| inline 64 | 28.445 | 28.539 | 12.523 | 55.97% | 55.98% | 57.09% |
| single 64 | 457.562 | 421.188 | 408.375 | 10.75% | 10.39% | 10.73% |
| split 64 | 521.062 | 482.000 | 472.938 | 9.24% | 8.91% | 9.19% |
| synthetic 256 | 27.562 | 27.594 | 4.469 | 83.79% | 83.73% | 83.52% |
| private 256 | 12.531 | 12.500 | 4.562 | 63.59% | 63.73% | 63.94% |
| inline 256 | 119.812 | 120.375 | 56.875 | 52.53% | 52.49% | 52.33% |
| single 256 | 1813.000 | 1668.750 | 1617.750 | 10.77% | 10.52% | 10.70% |
| split 256 | 2026.000 | 1882.000 | 1827.000 | 9.82% | 8.90% | 9.90% |

### First dump with synthetic services

Fresh CLI processes compiled the builder before starting the timer. Each process constructed a new dumper, called it once and compared a digest of the complete generated code with pinned PHP. All digests agreed.
The first series loaded PhpDumper in advance across all three builds. The second included the first class load through the same loader for all three builds.
Each cell is a median elapsed time in milliseconds over 21 processes, with CLI OPcache enabled and no preload.

| Class load timed | Service count | Cache | PHP ms | Previous ms | Current ms | Elapsed saved vs PHP |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| No | 4 | single | 1.669 | 1.681 | 1.635 | 2.03% |
| No | 4 | split | 1.774 | 1.721 | 1.759 | 0.87% |
| No | 64 | single | 2.148 | 2.118 | 2.155 | -0.30% |
| No | 64 | split | 2.236 | 2.226 | 2.234 | 0.08% |
| Yes | 4 | single | 7.737 | 8.126 | 8.184 | -5.79% |
| Yes | 4 | split | 8.022 | 8.171 | 8.145 | -1.54% |
| Yes | 64 | single | 8.449 | 8.511 | 8.470 | -0.25% |
| Yes | 64 | split | 8.407 | 8.695 | 8.678 | -3.22% |

With the class loaded in advance, three of four CLI cases were faster. All four CLI cases that timed class loading took longer than pinned PHP.
A separate PHP-FPM run used one long-lived worker per build. Each request compiled a fresh builder, timed the first dump and checked its digest. The table gives median elapsed microseconds over 105 requests per build and case after one warmup.

| Preload | Service count | Cache | PHP µs | Previous µs | Current µs | Elapsed saved vs PHP |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| Off | 4 | single | 134.04 | 144.46 | 148.58 | -10.85% |
| Off | 4 | split | 174.92 | 180.88 | 186.33 | -6.53% |
| Off | 64 | single | 584.92 | 573.75 | 564.62 | 3.47% |
| Off | 64 | split | 673.38 | 649.50 | 650.71 | 3.37% |
| On | 4 | single | 129.17 | 140.25 | 140.04 | -8.42% |
| On | 4 | split | 165.79 | 168.92 | 172.67 | -4.15% |
| On | 64 | single | 578.88 | 567.54 | 553.75 | 4.34% |
| On | 64 | split | 674.17 | 647.75 | 639.17 | 5.19% |

The 64-service first dumps saved 3.37% to 5.19% compared with pinned PHP. Four services cost 4.15% to 10.85% more.

To isolate the four-service result, a second PHP-FPM run timed class loading, the first dump and a second dump in the same request. Each variant used 210 requests per layout and preload setting. The second dump had to match the first. The following medians in microseconds exclude the class load. The middle two columns use the current extension with the previous dumper source or with all three new native calls disabled in this dumper.

| Preload | Cache | PHP first | Previous source | New calls disabled | Current first | PHP second | Current second |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Off | single | 134.81 | 144.73 | 143.44 | 144.17 | 52.50 | 49.27 |
| Off | split | 177.83 | 183.04 | 183.19 | 185.81 | 79.06 | 75.90 |
| On | single | 137.98 | 146.17 | 145.73 | 147.65 | 52.67 | 50.25 |
| On | split | 177.04 | 181.44 | 183.02 | 183.96 | 78.94 | 75.83 |

Disabling the three new calls did not close the first-dump gap with pinned PHP. The second dump was faster than pinned PHP in each case. The single-service microbenchmarks benefited from binding the export functions once and using Zend's two-argument frameless calls where available. The cold performance requirement remains open.

### Cached application after service ID generation

The storefront ran 21 alternating rounds of 35 batches with 18 requests per batch, Doctrine ORM, SQLite and Twig.
Response digests and persisted data matched the reference. Times are medians in milliseconds per batch.

| Preload | PHP CPU ms | Current CPU ms | PHP elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: |
| Off | 1.725 | 1.551 | 1.723 | 1.552 |
| On | 1.742 | 1.553 | 1.743 | 1.555 |

These requests reuse the compiled container. The comparison measures the whole extension. Full component performance and FrameworkBundle integration remain open.

## Generated method and file maps

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) writes a lookup table for public services that the container can create. The [Rust selector](src/dependency_injection/factory_maps.rs) skips synthetic and private services. In a single file or with inline factories, every remaining service gets a method entry. When factories live in separate files, only services with the configured hot path tag and no deprecation stay in the method map. The file map gets the rest.

The [renderer](src/dependency_injection.rs) reads definitions in the existing PHP order. It uses the same name generator as individual factory methods. Both maps share reservations with the parent class and deprecated aliases. For example, if a hot service called `Shop\Item` and a cold service called `Cart\Item` compete for `getItemService`, the method gets the first available name. The file gets the next free suffix. PHP still adds deprecated aliases between those two passes.

The [bridge](src/zend_bridge.c) keeps both name tables in Zend. The first new reservation separates the arrays for writing. If every name is already known, Rust returns just the generated rows. PHP commits both tables together after the full pass succeeds. A custom definition later in the list can force PHP to replay the original loop, including its earlier reservations and application callbacks.
Numeric keys, complex exports, uninitialized lazy objects, referenced reservations, observers and nonstandard regular expression settings can also require the original PHP path. Only calls that a visible row uses bind the corresponding namespaced functions.

### Factory map checks

[Ten additional tests](tests/FactoryMapsTest.php) cover both cache layouts, inline factories, disabled tags, deprecations, name collisions, changed definitions and callbacks that affect later entries or throw.
[Direct checks](integration/di-factory-maps.php) verify copy-on-write behavior, references, lazy objects, the previous PCRE error and the timing of namespace overrides.
The [controller](integration/di-factory-controller-maps.php) alternates between two services for 20 requests after the cache moves. Each service is shared within a request and rebuilt after a reset. The runner crosses both layouts with all four PHP and Rust producer and consumer combinations.

On macOS arm64, PHP 8.5.6 and PHP 8.5.14 debug matched all 2,247 original DependencyInjection outcomes, including 4,974 assertions and ten unchanged skips. Reversing the hot path decision in an isolated extension caused five errors and five failures in the original suite. Three new tests and the controller cache check also rejected that build.
Five generated files matched byte for byte across pinned PHP, this branch with the extension disabled and the extension, with both preload settings on both PHP builds.
The CLI comparison covered 9,600 inputs and twelve override sequences across 24 combinations of backend, PHP build, preload and tracing JIT. Each reused PHP-FPM worker matched 19,200 cases with 24 collection checks.

### Factory map measurements

After building the release extension, run the [benchmark](benchmarks/di-factory-maps.php) with

```sh
python3 rust/tools/benchmark-json-controller.py --container-factory-maps --rounds 21 --iterations 1024 --extension rust/target/release/libsymfony_rust.dylib
```

Each builder registers 1, 4, 64 or 256 public services. The first service and every third one after it carry the hot path tag. The build cases reset both name tables and invoke the map generators through reflection. Repeat cases reuse the names. Dump cases time a new dumper and its complete output from an already compiled builder.
Times are medians over 21 rounds. The user CPU runs rotate pinned PHP, revision `4671bcd563` and this build. The first three numeric columns omit preload. Elapsed time comes from a separate two-backend run without preload. Percentages compare with pinned PHP.

| Case | PHP µs | Previous µs | Current µs | CPU saved | CPU saved with preload | Elapsed saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| build single 1 | 1.005 | 0.817 | 0.729 | 27.42% | 28.39% | 28.42% |
| repeat single 1 | 0.525 | 0.510 | 0.430 | 18.12% | 17.64% | 18.77% |
| dump single 1 | 20.195 | 17.203 | 17.898 | 11.37% | 11.70% | 8.59% |
| build split 1 | 1.290 | 1.085 | 0.944 | 26.85% | 27.14% | 26.52% |
| repeat split 1 | 0.778 | 0.772 | 0.639 | 17.77% | 16.71% | 18.31% |
| dump split 1 | 31.844 | 29.438 | 29.648 | 6.89% | 7.55% | 3.09% |
| build single 4 | 3.521 | 2.702 | 1.449 | 58.83% | 59.37% | 58.86% |
| repeat single 4 | 1.802 | 1.801 | 0.697 | 61.30% | 61.15% | 62.09% |
| dump single 4 | 46.727 | 43.523 | 41.711 | 10.73% | 8.82% | 8.99% |
| build split 4 | 4.164 | 3.350 | 2.026 | 51.34% | 51.44% | 51.61% |
| repeat split 4 | 2.453 | 2.441 | 1.143 | 53.42% | 52.82% | 52.79% |
| dump split 4 | 62.047 | 59.062 | 57.055 | 8.05% | 6.01% | 8.26% |
| build single 64 | 54.219 | 41.641 | 14.875 | 72.56% | 72.57% | 72.95% |
| repeat single 64 | 27.812 | 27.641 | 4.781 | 82.81% | 82.60% | 82.72% |
| dump single 64 | 570.875 | 549.062 | 525.125 | 8.01% | 10.28% | 7.08% |
| build split 64 | 60.297 | 47.109 | 17.797 | 70.48% | 70.46% | 70.42% |
| repeat split 64 | 32.625 | 33.062 | 7.266 | 77.73% | 77.72% | 78.25% |
| dump split 64 | 652.688 | 624.312 | 599.875 | 8.09% | 6.69% | 8.05% |
| build single 256 | 219.375 | 167.375 | 58.062 | 73.53% | 72.57% | 72.74% |
| repeat single 256 | 108.375 | 111.250 | 18.250 | 83.16% | 82.75% | 82.88% |
| dump single 256 | 2286.250 | 2201.000 | 2082.750 | 8.90% | 8.06% | 7.43% |
| build split 256 | 241.562 | 190.375 | 72.312 | 70.06% | 69.64% | 71.24% |
| repeat split 256 | 132.562 | 131.625 | 30.000 | 77.37% | 77.72% | 77.49% |
| dump split 256 | 2542.250 | 2437.500 | 2316.500 | 8.88% | 6.88% | 8.21% |

An earlier run overlapped other validation work. It measured a 3.42% user CPU regression for the one-service split dump. Rerunning all 24 cases without the concurrent suites gave the figures above. Both layouts at one service still used slightly more CPU than the previous extension without preload. Reusing cached names without copying either table improved the standalone repeat cases at that size.

### First dump with public factories

Fresh CLI processes compiled the builder before starting the timer. Each process constructed a new dumper, called it once and compared a digest of the complete generated code with pinned PHP. All digests agreed.
The first series loaded PhpDumper in advance across all three builds. The second included the first class load through the same loader for all three builds.
Each cell is a median elapsed time in milliseconds over 21 processes, with CLI OPcache enabled and no preload.

| Class load timed | Service count | Cache | PHP ms | Previous ms | Current ms | Elapsed saved vs PHP |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| No | 4 | single | 1.466 | 1.446 | 1.541 | -5.12% |
| No | 4 | split | 1.531 | 1.511 | 1.580 | -3.21% |
| No | 64 | single | 2.187 | 1.993 | 2.020 | 7.63% |
| No | 64 | split | 2.192 | 2.120 | 2.174 | 0.85% |
| Yes | 4 | single | 6.958 | 7.138 | 7.219 | -3.75% |
| Yes | 4 | split | 7.085 | 7.256 | 7.412 | -4.63% |
| Yes | 64 | single | 7.555 | 7.610 | 7.740 | -2.45% |
| Yes | 64 | split | 7.593 | 7.800 | 7.839 | -3.24% |

Six of the eight CLI cases were slower than pinned PHP. All four cases that included class loading were slower. With the class loaded in advance, both 64-service cases improved.
A separate PHP-FPM run used one long-lived worker per build. Each request compiled a fresh builder, timed the first dump and checked its digest. The table gives median elapsed microseconds over 105 requests per build and case after one warmup.

| Preload | Service count | Cache | PHP µs | Previous µs | Current µs | Elapsed saved vs PHP |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| Off | 4 | single | 133.04 | 138.04 | 140.88 | -5.89% |
| Off | 4 | split | 181.83 | 182.33 | 194.96 | -7.22% |
| Off | 64 | single | 652.42 | 639.96 | 629.96 | 3.44% |
| Off | 64 | split | 741.67 | 728.38 | 708.25 | 4.51% |
| On | 4 | single | 128.75 | 132.17 | 135.17 | -4.98% |
| On | 4 | split | 161.54 | 160.42 | 167.29 | -3.56% |
| On | 64 | single | 665.75 | 663.96 | 630.17 | 5.34% |
| On | 64 | split | 749.62 | 730.04 | 708.38 | 5.50% |

The 64-service first dumps saved 3.44% to 5.50% compared with pinned PHP. Four services cost 3.56% to 7.22% more.
A follow-up compared 210 requests per layout and build at four services. It timed the class load, first dump and second dump separately. Without preload the class load accounted for less than 1 µs of the difference between this extension and pinned PHP. With preload the class load took at most 0.25 µs on both. All four second dumps improved.
Returning directly to the PHP map loops in the same extension changed first-dump medians by at most 1.6 µs. A shorter PHP wrapper slowed all four first dumps. These numbers do not establish a gain for a cold container.

### Cached application after factory compilation

The storefront ran 21 alternating rounds of 35 batches with 18 requests per batch, Doctrine ORM, SQLite and Twig.
Response digests and persisted data matched the reference. Times are medians in milliseconds per batch.

| Preload | PHP CPU ms | Current CPU ms | PHP elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: |
| Off | 1.829 | 1.750 | 1.858 | 1.785 |
| On | 1.858 | 1.783 | 1.893 | 1.806 |

These requests reuse the compiled container. The comparison measures the whole extension. Full component performance and FrameworkBundle integration remain open.

## Generated alias map

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) gets the aliases from the builder and sorts its local copy with PHP's `ksort`. For a regular table of Symfony aliases, [Rust](src/dependency_injection/container_maps.rs) emits the rows of the constructor's alias map.
If `route.book` points to `shop.controller` and that alias points to `catalog.controller`, both rows point directly to `catalog.controller`.
A deprecated alias has no row of its own. Other aliases can still follow it to reach the service.

The [bridge](src/zend_bridge.c) looks up each target using Zend's array key rules. Rust allocates a table of final targets on the first indirect link and records the result for every position it crosses.
A long chain with many starting points is traversed once. A walk longer than the number of slots returns control to PHP. No borrowed ID or cached position survives the call.
Rust escapes quotes and backslashes in byte strings. Numeric keys, newlines, NUL bytes, custom aliases, uninitialized lazy objects, observers and custom export functions retain the PHP path.
An empty input still has a distinct representation from a table containing only deprecated aliases. PHP binds the original export functions on the first visible row.

### Alias map checks

[Ten new tests](tests/ContainerMapsTest.php) cover sorting, deprecations, shared targets, byte strings, numeric keys, a 150-link chain and callbacks that change their result or throw.
[Direct checks](integration/di-container-maps.php) also exercise an uninitialized lazy object, cycles, rebuilding after a change and six namespace binding scenarios.
The [controller](integration/di-alias-controller.php) serves 20 requests through an alias after the compiled directory moves. Each reset must produce a new controller shared by both aliases and the service ID.
The runner compares every file before crossing both cache formats and all four PHP and Rust producer and consumer combinations.

On macOS arm64, PHP 8.5.6 and PHP 8.5.14 debug matched the 2,247 original DependencyInjection outcomes with 4,974 assertions and ten unchanged skips.
Replacing the final target in an isolated build caused two errors and six failures in the original suite. Six new tests and the moved cache check also rejected that build.
Five cache files matched byte for byte on pinned PHP, the PHP path in this branch and the extension, with and without preload on both PHP builds.
The CLI comparison covered 9,600 maps and twelve hook sequences across 24 combinations of backend, PHP build, preload and tracing JIT. Each reused PHP-FPM worker matched 19,200 cases with 24 collection checks.

### Alias map measurements

After building the release extension, run the [benchmark](benchmarks/di-container-maps.php) with

```sh
python3 rust/tools/benchmark-json-controller.py --container-maps --rounds 21 --iterations 1024 --extension rust/target/release/libsymfony_rust.dylib
```

The first eight cases time a single map through reflection. The small, medium and large cases have 4, 64 and 512 aliases. The chain has 96 links. The last four rows time complete dumps of an already compiled builder with one public alias per service.
Times show medians over 21 rounds. User CPU measurements rotate pinned PHP, revision `22ecc1871c` and this build. The first three numeric columns omit preload. Elapsed time comes from a separate two-backend comparison without preload. All percentages compare with pinned PHP. Other processes shared the machine.

| Case | PHP µs | Previous µs | Current µs | CPU saved | CPU saved with preload | Elapsed saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| empty | 0.062 | 0.062 | 0.061 | 2.07% | 4.73% | 1.57% |
| one | 0.493 | 0.494 | 0.375 | 23.98% | 23.20% | 24.24% |
| small | 1.741 | 1.763 | 0.579 | 66.76% | 66.12% | 66.33% |
| medium | 27.258 | 27.461 | 6.332 | 76.77% | 77.13% | 77.28% |
| large | 227.156 | 222.125 | 58.969 | 74.04% | 73.82% | 74.17% |
| chained | 249.200 | 248.924 | 11.300 | 95.47% | 95.50% | 95.48% |
| deprecated | 16.234 | 16.285 | 4.961 | 69.44% | 69.66% | 69.70% |
| qualified | 58.734 | 58.477 | 17.086 | 70.91% | 70.81% | 70.97% |
| single 4 | 52.234 | 49.586 | 48.414 | 7.31% | 6.41% | 9.01% |
| split 4 | 70.297 | 67.102 | 64.930 | 7.64% | 5.48% | 7.74% |
| single 64 | 663.312 | 644.438 | 625.875 | 5.64% | 6.24% | 6.62% |
| split 64 | 745.500 | 730.438 | 710.188 | 4.74% | 3.70% | 6.71% |

### First dump with service aliases

Fresh CLI processes compiled the builder before starting the timer. Each process constructed a new dumper, called it once and compared a digest of the complete generated code with pinned PHP. All digests agreed.
The first series loaded PhpDumper in advance across all three builds. The second included the first class load through the same loader for all three builds.
Each cell is a median elapsed time in milliseconds over 21 processes, with CLI OPcache enabled and no preload.

| Class load timed | Service count | Cache | PHP ms | Previous ms | Current ms | Elapsed saved vs PHP |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| No | 4 | single | 1.527 | 1.478 | 1.523 | 0.27% |
| No | 4 | split | 1.540 | 1.505 | 1.585 | -2.92% |
| No | 64 | single | 2.116 | 2.114 | 2.156 | -1.86% |
| No | 64 | split | 2.221 | 2.231 | 2.212 | 0.40% |
| Yes | 4 | single | 7.026 | 7.074 | 7.160 | -1.91% |
| Yes | 4 | split | 7.059 | 7.126 | 7.199 | -1.99% |
| Yes | 64 | single | 7.663 | 7.774 | 7.674 | -0.15% |
| Yes | 64 | split | 7.861 | 7.800 | 7.829 | 0.41% |

Five of eight CLI medians were slower than pinned PHP. The largest additional cost was 2.92% for a split cache with four services and the class already loaded.
A separate PHP-FPM run used one long-lived worker per build. Each request compiled a fresh builder, timed the first dump and checked its digest. The table gives median elapsed microseconds over 105 requests per build and case after one warmup.

| Preload | Service count | Cache | PHP µs | Previous µs | Current µs | Elapsed saved vs PHP |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| Off | 4 | single | 132.58 | 138.50 | 138.58 | -4.52% |
| Off | 4 | split | 156.42 | 159.62 | 157.00 | -0.37% |
| Off | 64 | single | 740.92 | 735.58 | 709.00 | 4.31% |
| Off | 64 | split | 841.79 | 824.38 | 798.21 | 5.18% |
| On | 4 | single | 122.38 | 127.79 | 127.29 | -4.02% |
| On | 4 | split | 153.75 | 155.38 | 154.92 | -0.76% |
| On | 64 | single | 739.50 | 724.83 | 705.21 | 4.64% |
| On | 64 | split | 823.79 | 811.58 | 798.67 | 3.05% |

The 64-service first dumps saved 3.05% to 5.18% compared with pinned PHP. Four services still cost 0.37% to 4.52% more. The single-file case without preload was within 0.1% of the preceding extension at that size.

### Cached application after alias compilation

The storefront ran 21 alternating rounds of 35 batches with 18 requests per batch, Doctrine ORM, SQLite and Twig.
Response digests and persisted data matched the reference. Times are medians in milliseconds per batch.

| Preload | PHP CPU ms | Current CPU ms | PHP elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: |
| Off | 1.594 | 1.447 | 1.596 | 1.448 |
| On | 1.597 | 1.470 | 1.597 | 1.474 |

These requests reuse the compiled container. The comparison measures the whole extension. Full component performance and FrameworkBundle integration remain open.

## Inherited method names

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) reserves names before generating service factories. A protected method called `getPageService` forces the factory for `page` to use `getPage2Service`. A private method in an ancestor leaves the name available.
The builder still supplies the reflection object, even when it points to a different base class.

For a standard reflection object, the [Zend bridge](src/zend_bridge.c) reads the loaded class without triggering autoloading or constructing a reflection object per method. It lends batches of up to 64 entries to [Rust](src/dependency_injection/inherited_methods.rs).
Rust checks visibility, declaring scope and the ASCII case of each key. Zend inserts accepted keys into a PHP array in reflection order. An empty table reuses PHP's empty array.
A noncanonical key discards the partial result and retries through PHP. The bridge keeps no PHP references after the call.

Custom reflection, closures, observers and namespace overrides use PHP. The first nonempty map calls the original unqualified `strtolower` to preserve PHP's function binding if a later lookup falls back to reflection. An empty map leaves that call unbound.
The PHP path also supports installations that still load the preceding extension.

### Inherited method checks

[Ten additional tests](tests/InheritedMethodsTest.php) check visibility, class and trait aliases, custom reflection, exceptions and replacing the base class.
[Integration checks](integration/di-inherited-methods.php) compare the native result directly with reflection and exercise overrides registered before and after the first lookup.
In an isolated build, skipping private declarations and reserving extra factory suffixes broke the original conflicting-method test, seven additional tests and the [storefront cache check](integration/di-dumper-names.php).

On macOS arm64, PHP 8.5.6 and PHP 8.5.14 debug reproduced all 2,247 original DI outcomes including ten skips and 4,974 assertions.
Nine generated files matched byte for byte across pinned PHP, the current tree in PHP mode and the extension on both PHP builds, with and without preload.
The controller ran from moved single and split caches with all four producer and consumer combinations.
Local comparisons covered 768 generated classes, 9,600 cases and twelve namespace binding sequences. Each reused PHP-FPM worker matched 19,200 cases with 24 garbage collection checks.
PHPStan level 5 reported the same 23 diagnostics in the original and current dumper.

### Method table measurements

Run the [benchmark](benchmarks/di-inherited-methods.php) after building the release extension.

```sh
python3 rust/tools/benchmark-json-controller.py --container-inherited-methods --rounds 21 --iterations 1024 --extension rust/target/release/libsymfony_rust.dylib
```

The first five rows measure one initialization through reflection over 1,024 repetitions. The last four measure a complete dump with a new dumper and a previously compiled builder, using 128 repetitions at four services and 16 at 64.
The first three numeric columns show median user CPU microseconds over 21 rotating rounds without preload. The previous revision was `e935983056`. The elapsed column comes from the separate two-backend benchmark without preload. Percentages compare with pinned PHP. Other jobs shared the machine.

| Case | PHP µs | Previous µs | Current µs | CPU saved | CPU saved with preload | Elapsed saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| empty | 0.51 | 0.50 | 0.49 | 4.00% | 1.52% | 0.13% |
| child | 1.71 | 1.69 | 1.46 | 14.68% | 12.88% | 13.91% |
| internal | 5.24 | 5.26 | 1.26 | 75.92% | 75.72% | 75.85% |
| container | 6.13 | 7.17 | 2.21 | 63.98% | 63.80% | 63.94% |
| builder | 21.37 | 21.23 | 4.35 | 79.64% | 79.61% | 79.55% |
| single 4 | 96.81 | 95.06 | 90.41 | 6.61% | 6.08% | 7.03% |
| split 4 | 131.08 | 129.61 | 123.80 | 5.55% | 5.26% | 3.57% |
| single 64 | 1206.88 | 1153.19 | 1151.06 | 4.62% | 5.02% | 5.21% |
| split 64 | 1378.00 | 1323.94 | 1327.06 | 3.70% | 5.57% | 3.91% |

### Initial dump with inherited methods

Fresh CLI processes compiled the builder before starting the timer. Each process constructed a new dumper, called it once and compared a digest of the complete generated code with pinned PHP. All digests agreed.
The first series loaded PhpDumper in advance across all three builds. The second included the first class load through the same loader for all three builds.
Each cell is a median elapsed time in milliseconds over 21 processes, with CLI OPcache enabled and no preload.

| Class load timed | Service count | Cache | PHP ms | Previous ms | Current ms | Elapsed saved vs PHP |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| No | 4 | single | 1.388 | 1.374 | 1.426 | -2.73% |
| No | 4 | split | 1.438 | 1.417 | 1.445 | -0.47% |
| No | 64 | single | 1.893 | 1.850 | 1.888 | 0.25% |
| No | 64 | split | 2.051 | 1.995 | 2.042 | 0.41% |
| Yes | 4 | single | 6.632 | 6.755 | 6.671 | -0.59% |
| Yes | 4 | split | 6.544 | 6.588 | 6.613 | -1.06% |
| Yes | 64 | single | 7.089 | 7.098 | 7.133 | -0.63% |
| Yes | 64 | split | 7.210 | 7.241 | 7.242 | -0.45% |

Six of eight CLI medians were slower than pinned PHP. The differences when timing the class load were all under 1.1%.
A separate PHP-FPM run used one long-lived worker per build. Each request compiled a fresh builder, timed the first dump and checked its digest. The table gives median elapsed microseconds over 105 requests per build and case after one warmup.

| Preload | Service count | Cache | PHP µs | Previous µs | Current µs | Elapsed saved vs PHP |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| Off | 4 | single | 265.75 | 291.83 | 285.29 | -7.35% |
| Off | 4 | split | 332.67 | 349.33 | 341.96 | -2.79% |
| Off | 64 | single | 1385.38 | 1351.79 | 1345.50 | 2.88% |
| Off | 64 | split | 1536.54 | 1541.33 | 1524.58 | 0.78% |
| On | 4 | single | 235.75 | 255.92 | 253.08 | -7.35% |
| On | 4 | split | 302.33 | 316.46 | 306.29 | -1.31% |
| On | 64 | single | 1346.38 | 1325.25 | 1310.92 | 2.63% |
| On | 64 | split | 1562.88 | 1534.58 | 1499.08 | 4.08% |

The 64-service dumps saved 0.78% to 4.08% compared with pinned PHP. Four services still cost 1.31% to 7.35% more. All eight FPM medians improved over the previous extension.
A separate probe timed reflection and naming for 210 requests per case. Without preload, method table initialization for four namespaced IDs took 33.83 µs on PHP, 40.56 µs on the previous extension and 33.85 µs here.
The first name cost 5.38, 7.62 and 7.46 µs respectively. The total for four IDs still rose from 43.48 to 46.04 µs compared with pinned PHP. For 64 IDs it fell from 134.00 to 95.40 µs.

### Cached storefront comparison

The storefront ran 21 alternating rounds of 35 batches with 18 requests per batch, Doctrine ORM, SQLite and Twig.
Response digests and persisted data matched the reference. Times are medians in milliseconds per batch.

| Preload | PHP CPU ms | Current CPU ms | PHP elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: |
| Off | 1.461 | 1.313 | 1.460 | 1.312 |
| On | 1.457 | 1.333 | 1.456 | 1.333 |

These requests reuse the compiled container. The comparison measures the whole extension. Full component performance and FrameworkBundle integration remain open.

## Generated factory and local variable names

[PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) checks its exact service ID cache before asking [Rust](src/dependency_injection/dumper_names.rs) for a method name.
Rust drops a namespace prefix only if the last separator has a nonempty suffix. It applies Symfony's word boundaries before removing punctuation and preserves bytes from 0x7f to 0xff.
The lookup checks the live lowercase method table, including inherited names. Collisions reuse a lowercase buffer for decimal suffixes starting at 2. Only the accepted suffix is copied to the mixed-case name.
PHP records both keys and resets them when the base class changes.

Local names use 26 letters for the first position and 37 symbols for each subsequent position, least significant first.
Rust skips consecutive reserved names in the same call. A sequential result is a string. After a skip the result also includes the next counter.
The [bridge](src/zend_bridge.c) uses a fixed buffer for locals. The PHP object owns the counter, names and reserved list. No service or PHP value is held by Rust between calls.

The first eligible call takes the PHP path to bind the original unqualified functions. A separate first call binds the optional substring operation.
Custom functions, execution observers, a pending PCRE error and nonstandard PCRE limits retain the original behavior. Unusual counter values and unsupported reserved lists also use PHP.
Applications can run with the previous extension during an upgrade. Both helpers are optional in the PHP reference tree.

### Cache compatibility

The [ten additional tests](tests/DumperNamesTest.php) cover inherited names, ID collisions, binary strings, counter boundaries and filenames.
The [integration runner](tools/test-event-dispatcher-integrations.py) checks 26 direct results and three namespace binding sequences. The [storefront controller](integration/di-dumper-names.php) inherits an occupied factory name.
The runner compares every file before serving requests from a moved cache. Both single-file and split caches serve 20 requests per producer and consumer pair with a reset after each request.
Changing the method prefix and local alphabet in an isolated Rust build caused 65 original failures and ten additional failures. The controller also rejected the generated cache.

Local checks used PHP 8.5.6 and PHP 8.5.14 debug on macOS arm64. All 2,247 original DI tests retained their outcomes, including ten skips and 4,974 assertions.
The nine generated files were byte-identical across pinned PHP, the current tree in PHP mode and the extension, with and without preload on both PHP builds.
A standalone comparison covered 12,800 method requests and 51,200 local variables. Another check ran 9,600 cases and twelve hook sequences across 24 combinations of backend, PHP build, preload and tracing JIT.
The synthetic base class in that check fixes the inherited method list because the current container has extra private helpers. The original suite and cache comparisons use the real container.
Each reused PHP-FPM worker matched the reference across 19,200 cases and 24 collection checks. PHPStan level 5 reported the same 23 diagnostics in the dumper as on pinned PHP.

### Dumper measurements

Run the [benchmark](benchmarks/di-dumper-names.php) after the release build.

```sh
python3 rust/tools/benchmark-json-controller.py --container-dumper-names --rounds 21 --iterations 1024 --extension rust/target/release/libsymfony_rust.dylib
```

Each sample runs 1,024 batches of 64 names, 256 batches for collisions, or 16 complete dumps of a compiled 64-service builder.
Method measurements include initialization of the parent method map. The first six rows use reflection. The last two time the public dump operation.
The table shows medians over 21 rounds. The first three numerical columns are user CPU microseconds per batch without preload, rotating the pinned reference, the preceding extension at `34f39f7caf` and the current extension. Elapsed time uses the two-backend benchmark without preload.
All percentages compare with pinned PHP. Other jobs shared the machine.

| Case | PHP µs | Previous µs | Current µs | CPU saved | CPU saved with preload | Elapsed saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| plain | 41.44 | 41.85 | 26.67 | 35.62% | 33.23% | 34.65% |
| controllers | 36.23 | 36.93 | 27.14 | 25.08% | 25.84% | 25.02% |
| collisions | 237.94 | 238.54 | 74.59 | 68.65% | 68.61% | 68.29% |
| locals | 8.13 | 8.12 | 6.74 | 17.08% | 17.17% | 16.34% |
| long | 12.64 | 12.65 | 7.71 | 39.02% | 39.32% | 39.21% |
| reserved | 12.90 | 12.90 | 7.80 | 39.52% | 39.82% | 39.74% |
| single | 726.88 | 717.75 | 691.44 | 4.88% | 4.84% | 3.38% |
| split | 834.75 | 820.44 | 798.00 | 4.40% | 3.99% | 4.78% |

### First container dump

Fresh CLI processes compiled the builder before starting the timer. Each process constructed a new dumper, called it once and compared a digest of the complete generated code with pinned PHP. All digests agreed.
The first series loaded PhpDumper in advance across all three builds. The second included the first class load through the same loader for all three builds.
Each cell is a median elapsed time in milliseconds over 21 processes, with CLI OPcache enabled and no preload.

| Class load timed | Service count | Cache | PHP ms | Previous ms | Current ms | Elapsed saved vs PHP |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| No | 4 | single | 3.110 | 3.121 | 3.159 | -1.55% |
| No | 4 | split | 3.919 | 3.978 | 3.911 | 0.19% |
| No | 64 | single | 5.690 | 5.630 | 5.809 | -2.09% |
| No | 64 | split | 6.508 | 6.745 | 6.619 | -1.72% |
| Yes | 4 | single | 19.526 | 19.841 | 20.005 | -2.45% |
| Yes | 4 | split | 21.995 | 22.207 | 22.210 | -0.98% |
| Yes | 64 | single | 17.245 | 17.407 | 17.833 | -3.41% |
| Yes | 64 | split | 19.710 | 19.413 | 19.216 | 2.50% |

CLI startup results varied with process load. The first dump remains slower in six of eight comparisons.
A separate PHP-FPM run used one long-lived worker per build. Each request compiled a fresh builder, timed the first dump and checked its digest. The table gives median elapsed microseconds over 105 requests per build and case after one warmup.

| Preload | Service count | Cache | PHP µs | Previous µs | Current µs | Elapsed saved vs PHP |
| --- | ---: | --- | ---: | ---: | ---: | ---: |
| Off | 4 | single | 372.75 | 398.62 | 408.62 | -9.62% |
| Off | 4 | split | 471.42 | 487.88 | 492.54 | -4.48% |
| Off | 64 | single | 2191.46 | 2191.92 | 2092.00 | 4.54% |
| Off | 64 | split | 1513.17 | 1505.75 | 1467.38 | 3.03% |
| On | 4 | single | 209.67 | 223.25 | 227.75 | -8.63% |
| On | 4 | split | 305.54 | 316.46 | 318.38 | -4.20% |
| On | 64 | single | 1516.08 | 1529.88 | 1478.54 | 2.48% |
| On | 64 | split | 1893.00 | 1957.96 | 1866.58 | 1.40% |

The 64-service dumps improved in all four FPM comparisons. At four services the first dump still costs 4.20% to 9.62% more than pinned PHP and 0.61% to 2.51% more than the preceding extension.
A second FPM probe timed reflection and naming separately for 210 requests per case. For four namespaced IDs without preload, initializing the method table took 29.13 µs on PHP, 35.46 µs on the preceding extension and 35.58 µs here.
The first name, including binding the PHP functions, took 4.17, 4.13 and 6.00 µs respectively. The three subsequent names took 3.54, 3.79 and 3.79 µs.
With 64 IDs the total for initialization and naming fell from 124.08 to 91.00 µs. The small cold path remains open.

### Cached storefront

The storefront ran 21 alternating rounds of 35 batches with 18 requests per batch, Doctrine ORM, SQLite and Twig.
Response digests and persisted data matched the reference. Times are medians in milliseconds per batch.

| Preload | PHP CPU ms | Current CPU ms | PHP elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: |
| Off | 3.429 | 3.144 | 3.438 | 3.160 |
| On | 3.384 | 3.123 | 3.390 | 3.129 |

These requests reuse the compiled container. The comparison measures the whole extension. Full component performance and FrameworkBundle integration remain open.

## Before and after constraints

[BeforeAfterSorter](../src/Symfony/Component/DependencyInjection/Compiler/BeforeAfterSorter.php) orders [tagged services](../src/Symfony/Component/DependencyInjection/Compiler/PriorityTaggedServiceUtil.php) and [decorators](../src/Symfony/Component/DependencyInjection/Compiler/DecoratorServicePass.php).
The [Rust adapter](src/dependency_injection.rs) reads the current seed, aliases and constraint lists on every call. It expands each alias in the order supplied by PHP, ignores unknown IDs and self references, and keeps the caller's direction names, including `within` and `around`.
At most twelve names use a linear lookup. Larger groups use a hash table keyed by borrowed bytes. The [bridge](src/zend_bridge.c) copies the original strings or keys to Zend arrays.
No PHP objects or graph edges survive the call in Rust.

The [graph](src/dependency_injection/order_constraints.rs) uses a stack of vertices and predecessor positions. Visiting a predecessor at first use, then skipping it on later visits, reproduces the order of the PHP recursion.
An edge from A to B requires the priority of A to be at least the priority of B. A forward traversal carries upper bounds and a reverse traversal carries lower bounds.
A declared priority fixes both bounds. An undeclared priority takes the feasible value closest to zero.
The algorithm checks the final intervals together before clamping. If every effective priority is equal, the first traversal already has the desired order. Otherwise the original registration position breaks priority ties in the second traversal.

Cycles, contradictory priorities and unsupported inputs return to PHP before any callback or result becomes visible.
This preserves the cycle path, the neighbor named in a conflict and the exception text. PHP also handles mixed priorities, references, sparse lists and custom namespace functions.
Without constraints the seed-only method still returns the original array, including its keys.
The PHP class checks for the new function so it also works with the preceding extension.

### First use and callbacks

A compiler pass can declare a namespace function between two calls. PHP with OPcache can share a function resolution between two call sites that remain independent without optimization.
On the first successful native sort through each branch, PHP binds the original operations on an empty list, retaining just one free item if the branch reached `min` and `max`.
The result always comes from the native traversal in this case. The request-local flags record which calls have bound, and a direct call to the extension cannot set them.

- [Ten additional cases](tests/OrderConstraintsTest.php) cover extreme priorities, binary aliases, chains, contradictions, cycles and recovery. The [integration runner](tools/test-event-dispatcher-integrations.py) checks 32 native outcomes and early and late overrides.
- [The controller](integration/di-order-constraints.php) places a notice before another service that must precede both occurrences of an aliased service. Each backend compiles a container. Both backends then use each moved cache for 20 requests with resets.
- A comparison covered all 4,096 combinations of six directed edges between three distinct IDs and four choices of priority per ID. All results and exceptions matched with tracing JIT and both preload settings.
- The 9,600 generated cases and twelve override sequences agreed across the reference, PHP fallback and extension, with ordinary and debug PHP, preload and JIT on and off. The override sequences also matched without OPcache. Reused FPM workers matched 19,200 cases and 24 garbage collection checks per worker.
- Reversing the traversal in an isolated build exposed a clamp on crossed bounds when the traversal order was deliberately broken. After moving validation to the end of propagation, the same mutation failed 52 original and seven additional cases and the compiled controller check without aborting. The unmodified implementation passed 2,247 original cases with 4,974 assertions and ten unchanged optional skips.

### Constraint sort measurements

The [benchmark](benchmarks/di-order-constraints.php) checks the source class and ordered output. The timed loop calls the public sorter with prepared inputs. The two seed-only workloads with 2 and 256 items use chains and the one with 32 items uses a fan-in. Other cases exercise priority maps.

```sh
python3 rust/tools/benchmark-json-controller.py --container-order-constraints --rounds 21 --iterations 1024
```

The command measures elapsed time without preload. A separate user CPU comparison rotated pinned PHP (`42c5c3beed`), the preceding extension (`fd4f36201e`) and this extension in fresh processes with OPcache on macOS arm64 and PHP 8.5.6.
Each of the 21 rounds included a warmup and 1,024 small calls, 128 calls for 32 services or 16 calls for 256 services.
The first three numerical columns give median user CPU nanoseconds per call without preload. All savings are relative to the pinned PHP build.

| Case | PHP ns | Previous ns | Current ns | CPU saved | CPU saved with preload | Elapsed saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| empty | 465.8 | 466.8 | 220.7 | 52.62% | 47.52% | 52.47% |
| single | 782.2 | 786.1 | 303.7 | 61.17% | 57.97% | 61.29% |
| limits | 1014.6 | 1014.6 | 326.2 | 67.85% | 64.52% | 67.51% |
| pair | 1253.9 | 1253.9 | 576.2 | 54.05% | 52.96% | 54.52% |
| chain | 11659.2 | 11649.4 | 1210.9 | 89.61% | 89.22% | 89.61% |
| reverse | 12611.3 | 12597.7 | 1213.9 | 90.37% | 90.01% | 90.41% |
| fixed | 10488.3 | 10509.8 | 1209.0 | 88.47% | 87.94% | 88.57% |
| aliases | 11369.1 | 11392.6 | 1272.5 | 88.81% | 88.61% | 88.81% |
| custom | 11428.7 | 11442.4 | 1280.3 | 88.80% | 88.33% | 88.98% |
| branches | 18382.8 | 18312.5 | 4976.6 | 72.93% | 72.22% | 73.03% |
| equal | 94382.8 | 94484.4 | 9156.2 | 90.30% | 90.26% | 90.22% |
| mixed | 20320.3 | 20484.4 | 1257.8 | 93.81% | 93.63% | 93.86% |
| free | 106859.4 | 107078.1 | 9210.9 | 91.38% | 91.28% | 91.49% |
| wide | 425312.5 | 422375.0 | 69687.5 | 83.61% | 83.86% | 83.50% |
| deep | 1432062.5 | 1439437.5 | 80687.5 | 94.37% | 94.55% | 94.51% |
| large | 251625.0 | 252187.5 | 8750.0 | 96.52% | 96.39% | 96.59% |

All 16 repeated workloads used less CPU and elapsed time than the reference. For the 256-item priority chain median elapsed time fell from 1,431 to 79 µs.

### First and second calls

A separate comparison ran one chain per new process with preloading and an alias at each link. The first service had priority 11. Every other service had to precede the one before it.
The second series registered the services and queried their tag in a ContainerBuilder before timing the first sort.
The table shows median elapsed microseconds for 21 alternating rounds per size on a repeat run. The initial series ran under varying host load and also showed a slowdown on four services.

| Setup | Services | PHP first µs | Previous first µs | Current first µs | PHP second µs | Current second µs |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| isolated | 4 | 19.17 | 19.88 | 25.50 | 6.33 | 1.58 |
| isolated | 64 | 126.04 | 126.58 | 48.92 | 108.88 | 13.17 |
| isolated | 256 | 697.12 | 698.50 | 85.29 | 635.79 | 42.12 |
| isolated | 1024 | 7030.46 | 7080.92 | 218.50 | 5819.75 | 153.88 |
| compiler | 4 | 18.25 | 18.88 | 22.33 | 6.54 | 1.62 |
| compiler | 64 | 125.88 | 129.29 | 47.46 | 111.17 | 13.04 |
| compiler | 256 | 754.46 | 750.50 | 86.04 | 630.92 | 41.62 |
| compiler | 1024 | 7121.92 | 7107.21 | 226.88 | 5834.33 | 159.17 |

The initial implementation ran the full PHP algorithm a second time on first use. Retaining only the necessary bindings, avoiding a hash table for small groups and reusing the first order for equal priorities reduced the overhead.
The four-item first call is still slower than PHP. Removing the binding step changed observable namespace overrides when OPcache was disabled.
This remains an open performance case.

### Compiling controllers with constraints

The compilation workload builds 16 public controllers with 64 repositories, 16 aliases, one unused service and 128 parameters.
Each iterator has four repositories. Two acquire their priorities through a chain ending at an alias.
Eight controllers use an indexed iterator and eight use an unindexed iterator.
After timing compilation, the check verifies the service keys and order, repeated traversal, shared identities, retained parameters and removal of the unused service.
The table reports median milliseconds per compilation over 21 rounds of 32 compilations.
Total CPU includes user and system time.

| Preload | PHP total CPU ms | Previous total CPU ms | Current total CPU ms | PHP elapsed ms | Previous elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Off | 7.545 | 6.736 | 6.591 | 7.573 | 6.764 | 6.606 |
| On | 7.764 | 6.955 | 6.742 | 7.781 | 6.979 | 6.766 |

The extension used 12.63% less total CPU than pinned PHP without preload and 13.15% less with preload.
Relative to the previous extension the savings were 2.15% and 3.06% respectively. Elapsed time fell by 2.33% and 3.06%.

The cached storefront ran 21 alternating rounds of 35 batches with 18 requests per batch, Doctrine ORM, SQLite and Twig.
The response digests, route cache checks and persisted data matched the reference.
The table shows median milliseconds per batch.

| Preload | PHP CPU ms | Current CPU ms | PHP elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: |
| Off | 1.597 | 1.427 | 1.599 | 1.426 |
| On | 1.609 | 1.483 | 1.619 | 1.486 |

The storefront reuses the compiled container, so these numbers measure the whole extension. The host also ran other workloads. Elapsed times varied substantially between batches.
The component performance and FrameworkBundle integration checks remain open.

## Tagged service references

The [priority trait](../src/Symfony/Component/DependencyInjection/Compiler/PriorityTaggedServiceTrait.php) now asks [Rust](src/dependency_injection/tagged_order.rs) to choose the reference type while ranking unconstrained services. The [Zend writer](src/zend_bridge.c) reads the original rows in that order, so it never constructs an intermediate array of sorted rows. An unindexed iterator creates plain `Reference` objects. Indexed entries with a class create `TypedReference` objects. Only an exact match between class and service ID can retain a distinct index as the argument name.

Indexed iterators keep the first position of a key and the last value written to it. Zend handles the conversion of numeric string keys. This differs from [class maps](#tagged-class-map-resolution), which keep the first value. Each pass produces fresh objects, and earlier snapshots retain their own references.

The helper checks the loaded classes before sorting. The first implementation sorted twice when a class still needed autoloading, and a matching property layout alone let an alternate `Reference.php` skip its constructor. The writer now checks the constructor instructions and ordinary properties on PHP 8.5. An unexpected layout, additional constructor work, execution observers, constrained tags, references to input slots and unsupported key conversions keep the PHP loop. The original call to `uasort()` still binds on first use in each trait consumer.

### Tagged reference checks

- [Six tests](tests/TaggedReferencesTest.php) check typed names, integer and binary keys, duplicate indexes, occurrence order, constraints and repeated passes. A separate build discarding names passed the 2,247 original DI cases but failed two of these tests with and without preload.
- The [integration probe](integration/di-tagged-references.php) exercises autoloading, malformed rows, repeated compilation passes and direct native results. The [runner](tools/test-event-dispatcher-integrations.py) checks an alternate constructor with observable side effects.
- On macOS arm64, PHP 8.5.6 and debug PHP 8.5.14 matched the pinned source across 1,024 generated collections, including weak references after a second pass. Six PHP-FPM workers each ran 12 requests with 128 collections. A PHP pass registered tagged handlers for eight controllers. Generated PHP and 480 responses per backend matched across single-file, split and inline caches with and without preload.

### Tagged reference measurements

Run [the benchmark](tools/benchmark-json-controller.py) with `--container-tagged-references --rounds 31 --iterations 4096` and repeat with `--preload-compiler`. The [fixture](benchmarks/di-tagged-references.php) checks serialized references and iterates a real compiled consumer. The table reports median microseconds per call on PHP 8.5.6. The previous extension column comes from separate alternating runs against [a4645b0531](https://github.com/taciclei/symfony/commit/a4645b0531b515682d68b04a678ef6edc2b80fbd) without preload.

| Tagged services | PHP µs | Native µs | PHP preload µs | Native preload µs | Time saved vs previous extension |
| --- | ---: | ---: | ---: | ---: | ---: |
| plain 4 | 7.94 | 4.13 | 7.96 | 4.14 | 7.53% |
| priority 4 | 8.00 | 4.15 | 8.01 | 4.14 | 8.57% |
| typed 4 | 8.83 | 4.89 | 8.84 | 4.89 | 12.48% |
| numeric 4 | 8.81 | 4.88 | 8.82 | 4.87 | 12.90% |
| named 4 | 8.80 | 4.86 | 8.82 | 4.87 | 12.87% |
| duplicates 4 | 8.82 | 4.88 | 8.84 | 4.87 | 12.94% |
| plain 256 | 403.76 | 160.72 | 400.97 | 158.69 | 9.64% |
| priority 256 | 435.57 | 162.82 | 432.26 | 161.16 | 10.87% |
| typed 256 | 487.67 | 210.42 | 486.73 | 207.26 | 16.55% |
| numeric 256 | 491.34 | 211.04 | 485.78 | 208.71 | 16.56% |
| named 256 | 489.23 | 210.25 | 486.41 | 207.60 | 17.10% |
| duplicates 256 | 488.43 | 207.61 | 484.73 | 206.02 | 16.70% |
| compile 4 | 1044.14 | 906.07 | 837.62 | 650.06 | 4.08% |
| compile 64 | 2525.08 | 1490.48 | 2518.07 | 1496.23 | 4.28% |
| compile 256 | 8529.92 | 4781.38 | 8497.26 | 4737.22 | 2.08% |

Across 24 repeated pass cases, the extension saved 36.30% to 62.72% versus PHP across both modes and 3.13% to 17.10% versus the previous extension without preload. The three complete compilation cases saved 13.22% to 44.25% versus PHP with all native changes. Differences between adjacent builds on full compilation are sensitive to startup and host load.

Fresh requests were measured separately in PHP-FPM. Each of 201 requests per case timed the first and second passes over 4, 64 or 256 services. Using the same loading strategy across revisions, the first pass saved 9.08% to 53.74% versus PHP without preload and 13.39% to 58.57% when the compiler and reference classes were preloaded. Compared with the previous extension, the first pass without preload took up to 3.69% longer. Four plain services took 23.42 µs versus 22.58 µs. Preloading saved 3.78% to 14.34% on the first pass versus the previous extension. These measurements cover DI work within a request.

## Tagged iterator order

[PriorityTaggedServiceTrait](../src/Symfony/Component/DependencyInjection/Compiler/PriorityTaggedServiceTrait.php) supplies ordered references to compiler passes including [ResolveTaggedIteratorArgumentPass](../src/Symfony/Component/DependencyInjection/Compiler/ResolveTaggedIteratorArgumentPass.php).
For a plain unindexed service the [Rust adapter](src/dependency_injection.rs) uses the first occurrence, keeps an undeclared priority distinct from an explicit zero and preserves the original service ID.
PHP still handles defaults, attributes, decoration, parameter resolution, indexes and constraint collection. The [graph](#before-and-after-constraints) orders eligible groups.

The [Rust comparison](src/dependency_injection/tagged_order.rs) orders rows by descending priority, ascending tag position within the service, then original registration position.
For two services with two tags each and the same priority, the first tags precede both second tags.
The final comparison uses the unique source position, so an unstable sort can preserve the PHP tie order without a second sorting buffer.
Up to 16 ranks fit on the stack.
Signed decimal strings that fit in an integer are compared as integers without changing the original values.
Overflow, floating point and other mixed comparisons return to PHP.

When PHP still needs the sorted rows, the [Zend bridge](src/zend_bridge.c) copies the original array value for an unchanged order, including the flags on immutable OPcache arrays.
For a changed order it preserves each numeric key and copies the original row into a new Zend array.
Each trait consumer binds its original `uasort()` call on first use. Namespace overrides receive the complete list in PHP.
The extension keeps no service objects or callback references between calls.

### Constraint propagation with tracing JIT

A repeated workload stalled at case 2,969 on PHP 8.5.6 with tracing JIT in the fallback and the preceding extension.
The helper in [BeforeAfterSorter](../src/Symfony/Component/DependencyInjection/Compiler/BeforeAfterSorter.php) was still scanning edges after the bounds should have settled.
The existing cycle check guarantees a directed acyclic graph. For N items each path has at most N − 1 edges, and a complete pass propagates a bound across at least one edge of the path.
The PHP loop now stops on convergence or after N passes, preserving the original edge order and diagnostic sources.
[Long chains](integration/tagged-order-constraints.php) exercise both directions under tracing JIT.
A separate comparison covered all 4,096 combinations of the six possible directed edges among three distinct IDs and four priority choices per ID. Results and exceptions agreed with the reference.

### Tagged iterator checks

- [Ten additional tests](tests/TaggedOrderTest.php) exercise integer limits, repeated tags, index collisions, typed references, exclusions and mutations.
- The [integration runner](tools/test-event-dispatcher-integrations.py) checks 34 native outcomes, namespace overrides and lazy iteration through a [compiled catalog controller](integration/di-tagged-order.php). Each PHP and extension combination loads a moved container for 20 requests with resets.
- Reversing the native sort in an isolated build broke 16 original tests, eight additional cases and controller compilation. The original extension and PHP runs agreed on 2,247 DI tests, 4,974 assertions and the same ten optional skips.
- Release and debug PHP matched 9,600 generated cases and six override scenarios across 24 CLI configurations with preload and tracing JIT on and off. A separate check repeatedly copied and changed constant arrays 4,096 times per build and preload setting.
- Each reused PHP-FPM worker handled 19,200 observations and 24 cycle collection checks across successful and failing lookups. Pinned PHP, the PHP fallback and the extension agreed with and without preload.

### Tagged iterator measurements

The [benchmark](benchmarks/di-tagged-order.php) constructs the definitions and expected service order outside the timed loop.
Each query retrieves the tagged services, prepares the rows, sorts them and constructs the references.
The repeated case interleaves three occurrences per service. The two large cases use 256 services.

```sh
python3 rust/tools/benchmark-json-controller.py --container-tagged-order --rounds 21 --iterations 1024
```

The command measures elapsed time without preload.
The CPU comparison rotated pinned PHP (`42c5c3beed`), the preceding extension (`bcc1866c6a`) and this extension in fresh processes with OPcache on PHP 8.5.6, macOS arm64.
Each of 21 rounds used a warmup followed by 1,024 small queries, 128 queries for 32 services or 16 queries for 256 services.
The first three numerical columns give median user CPU nanoseconds per query without preload.
All savings are relative to the pinned reference.

| Case | PHP ns | Previous ns | Current ns | CPU saved | CPU saved with preload | Elapsed saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| empty | 705.1 | 658.2 | 644.5 | 8.59% | 8.85% | 8.38% |
| single | 2835.0 | 2466.8 | 2187.5 | 22.84% | 22.59% | 22.38% |
| pair | 5189.5 | 4404.3 | 3719.7 | 28.32% | 27.42% | 28.44% |
| defaults | 9106.4 | 7760.7 | 6259.8 | 31.26% | 31.62% | 31.51% |
| limits | 5121.1 | 4375.0 | 3741.2 | 26.95% | 27.13% | 27.46% |
| strings | 9835.9 | 8268.6 | 6533.2 | 33.58% | 32.83% | 32.52% |
| exclude | 6155.3 | 4832.0 | 4194.3 | 31.86% | 31.10% | 31.97% |
| constraints | 23672.9 | 22284.2 | 21318.4 | 9.95% | 9.72% | 13.10% |
| typed | 14601.6 | 13118.2 | 12646.5 | 13.39% | 13.53% | 19.01% |
| repeated | 22266.6 | 20966.8 | 17252.0 | 22.52% | 22.16% | 23.74% |
| sorted | 65406.2 | 54992.2 | 42007.8 | 35.77% | 34.77% | 34.38% |
| reverse | 69757.8 | 59843.8 | 42984.4 | 38.38% | 37.61% | 31.80% |
| ties | 66804.7 | 56484.4 | 42273.4 | 36.72% | 36.27% | 39.94% |
| mixed | 76000.0 | 65898.4 | 43351.6 | 42.96% | 43.28% | 43.10% |
| large | 718937.5 | 638437.5 | 351312.5 | 51.13% | 50.60% | 50.31% |
| indexed | 800187.5 | 727500.0 | 497562.5 | 37.82% | 38.55% | 36.15% |

All 16 queries took less elapsed time and used less user CPU than the pinned reference in this run.
Earlier measurements exposed extra work for empty lists and priorities stored as strings.
The final version reuses ordered input and parses signed integers directly.
Compared with the preceding extension, user CPU fell by 2.08% and 1.79% for empty queries, and by 20.99% and 21.45% for numeric strings, without and with preload respectively.
For 256 unindexed services the corresponding savings were 44.97% and 44.98%.

### Compiling controllers with tagged iterators

A separate check built a fresh container with 16 public controllers, 64 tagged repositories, one unused service and 128 parameters.
Eight controllers use an indexed iterator and eight use an unindexed iterator.
After timing compilation, the check verifies the service keys and order, repeated traversal, shared identities, retained parameters and removal of the unused service.
The table reports median milliseconds per compilation over 21 rounds of 32 compilations.
Total CPU includes user and system time.

| Preload | PHP total CPU ms | Previous total CPU ms | Current total CPU ms | PHP elapsed ms | Previous elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Off | 9.678 | 8.874 | 8.902 | 9.703 | 8.895 | 8.929 |
| On | 10.247 | 9.200 | 9.085 | 10.892 | 9.674 | 9.811 |

The extension used 8.01% less total CPU than pinned PHP without preload and 11.34% less with preload.
Compared with the preceding extension, total CPU rose by 0.33% without preload and fell by 1.25% with preload. Elapsed time rose by 0.38% and 1.42% respectively.
A second run of 21 rounds with 64 compilations per sample used 10.57% and 12.10% less total CPU than pinned PHP.
Relative to the preceding extension, total CPU rose by 0.31% without preload and fell by 0.30% with preload.
The small differences between the two extension builds do not establish a gain in full compilation.

The cached storefront ran 21 alternating rounds of 35 batches with 18 requests per batch, Doctrine ORM, SQLite and Twig.
The response digests, route cache checks and persisted data matched the reference.
The table shows median milliseconds per batch.

| Preload | PHP CPU ms | Current CPU ms | PHP elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: |
| Off | 3.361 | 2.981 | 3.366 | 2.985 |
| On | 3.238 | 2.941 | 3.240 | 2.942 |

The storefront reuses the compiled container, so these numbers measure the whole extension. The host also ran other workloads. Elapsed times varied substantially between batches.
The component performance and FrameworkBundle integration checks remain open.

## Service and resource tags

[ContainerBuilder](../src/Symfony/Component/DependencyInjection/ContainerBuilder.php) records the tag as used before calling the extension.
The [native scan](src/dependency_injection.rs) walks the current definitions in registration order.
It skips deleted buckets and keeps integer IDs, binary names, repeated attributes, empty lists and references inside each list.
Only matches allocate result storage. Zend owns the result and the attribute arrays.
There is no persistent index to invalidate after a call to `Definition::addTag()` or `clearTag()`.

The [selector](src/dependency_injection/tagged_services.rs) handles two queries.

- `findTaggedServiceIds()` skips excluded services before checking whether an abstract match is allowed.
- `findTaggedResourceIds()` requires the exclusion marker. A direct match needs a nonempty, truthy class name without percent signs and a standard parameter bag.

A failed guard discards the provisional output before entering the original PHP loop.
Subclasses, lazy objects, unsupported values, parameter substitution, reflection and exceptions keep their normal call order.
For example, resolving one resource can register another match on a later definition.
The first successful literal resource lookup binds `str_contains()` in the original parameter bag method.
An empty result does not bind that call.
PHP retains `findTags()` and `findUnusedTags()`, including the gaps left by duplicate tag names.

### Tag lookup checks

[Ten additional tests](tests/TaggedServicesTest.php) cover registration order, tag mutation, references, custom definitions and changes made before an exception.
The [integration runner](tools/test-event-dispatcher-integrations.py) checks 28 native outcomes and tests function overrides before a lookup, after a miss and after a hit.
The [catalog controller](integration/di-tagged-services.php) selects tagged services twice across a mutation and reads a resource tag.
The runner moves the generated container and exercises all four PHP and extension combinations for compilation and serving, with 20 requests and resets per combination.
The same checks passed with debug PHP and with preload.

An isolated build that reversed service exclusion caused 55 errors and 141 failures in the original DI suite, six failures in the additional tests and a failure during application compilation.
The normal extension matched all 2,247 original cases with 4,974 assertions and the same ten optional skips.
A separate local comparison covered 9,600 generated cases and six override scenarios across 24 CLI configurations.
Each PHP-FPM worker served 12 requests with 1,600 observations each and released cyclic references after successful and failing lookups.
The baseline, the PHP fallback and the extension agreed with preload on and off.

### Tag lookup measurements

The [benchmark](benchmarks/di-tagged-services.php) constructs each container outside the timed loop and verifies the complete final result.
The empty builder still has its built-in container definition. The sparse and dense cases add 32 services.
The three large cases add 256 definitions with no matches, 64 matching services or 256 matching resources.

```sh
python3 rust/tools/benchmark-json-controller.py --container-tagged-services --rounds 21 --iterations 1024
```

The command measures elapsed time without preload. A separate run measured user CPU with preload off and on.
Each process warmed up the same query and then ran 1,024 timed lookups.
The CPU comparison rotated pinned PHP (`42c5c3beed`), the previous extension (`49775f6187`) and the new extension over 21 rounds with OPcache on PHP 8.5.6, macOS arm64.
The first three columns of measurements give median user CPU nanoseconds per lookup without preload. All savings are relative to pinned PHP.

| Case | PHP ns | Previous ns | Current ns | CPU saved | CPU saved with preload | Elapsed saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| empty | 94.7 | 95.7 | 73.2 | 22.68% | 21.11% | 11.38% |
| miss | 135.7 | 135.7 | 85.9 | 36.69% | 35.66% | 27.31% |
| hit | 244.1 | 244.1 | 124.0 | 49.20% | 47.62% | 42.51% |
| excluded | 166.0 | 166.0 | 93.8 | 43.53% | 41.40% | 35.77% |
| numeric | 240.2 | 242.2 | 124.0 | 48.37% | 46.93% | 41.48% |
| child | 272.5 | 274.4 | 124.0 | 54.48% | 53.46% | 48.64% |
| binary | 243.2 | 243.2 | 124.0 | 49.00% | 48.28% | 37.31% |
| resource | 349.6 | 351.6 | 148.4 | 57.54% | 57.77% | 51.20% |
| abstract | 226.6 | 225.6 | 120.1 | 46.98% | 46.58% | 39.12% |
| sparse | 1537.1 | 1525.4 | 496.1 | 67.73% | 67.39% | 63.93% |
| dense | 4234.4 | 4217.8 | 1085.9 | 74.35% | 74.26% | 71.16% |
| none | 10673.8 | 10525.4 | 3146.5 | 70.52% | 69.26% | 65.77% |
| mixed | 19121.1 | 19361.3 | 4523.4 | 76.34% | 75.22% | 72.25% |
| resources | 62020.5 | 62059.6 | 11162.1 | 82.00% | 81.81% | 80.39% |

All 14 queries took less elapsed time and used less user CPU than the reference in this run.
The mixed service lookup took 4.94 µs instead of 17.79 µs. The resource query took 12.72 µs instead of 64.85 µs.
The user CPU savings for the mixed case relative to the preceding extension were 76.64% without preload and 75.01% with preload.

### Compiling controllers with tags

A separate check built a fresh container with 16 public controllers, 16 tagged repositories, 48 decorators, one excluded resource and 128 parameters.
A compiler pass finds the repositories and the resource before wiring the controllers.
The check verifies all three layers on each repository, controller identity, parameter retention and removal of the excluded resource.
The table reports median milliseconds per compilation over 21 rounds of 32 compilations.
Total CPU includes user and system time.

| Preload | PHP total CPU ms | Previous total CPU ms | Current total CPU ms | PHP elapsed ms | Previous elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Off | 6.925 | 5.979 | 5.924 | 6.930 | 5.976 | 5.921 |
| On | 3.688 | 3.200 | 3.194 | 3.687 | 3.199 | 3.194 |

The extension used 14.46% less total CPU than pinned PHP without preload and 13.38% less with preload.
Relative to the previous extension the differences were 0.93% and 0.17%, respectively.
These small differences do not establish an improvement in full compilation time.

The cached storefront ran 21 alternating rounds of 35 batches with 18 requests per batch, Doctrine ORM, SQLite and Twig.
The response digests, route cache checks and persisted data matched the reference.
The table shows median milliseconds per batch.

| Preload | PHP CPU ms | Current CPU ms | PHP elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: |
| Off | 5.989 | 5.494 | 6.007 | 5.504 |
| On | 3.401 | 3.119 | 3.405 | 3.125 |

The storefront reuses the compiled container, so these numbers measure the whole extension. The host also ran other workloads. Elapsed times varied substantially between batches.
The component performance and FrameworkBundle integration checks remain open.

## Decorator tag transfer

[DecoratorServicePass](../src/Symfony/Component/DependencyInjection/Compiler/DecoratorServicePass.php) keeps behavior tags such as `proxy` on the inner definition. It transfers role tags such as `kernel.event_listener` to the wrapper. The wrapper keeps its own attributes on a string key collision. A nested decorator receives the result of the previous transfer.

[Rust](src/dependency_injection/tagged_services.rs) visits behavior names in parameter order. A miss or null value leaves the role map intact. Each hit is removed, so a later duplicate or equivalent integer key cannot be selected twice. [Zend](src/zend_bridge.c) converts keys, separates the role map on the first hit and moves entries into the retained map. A dense string map already in the requested order can be shared until a write when it has an initial cursor, no previous integer keys and no nulls or references. Extra names still need validation. An empty keep list skips the helper.

PHP still reads the inner tags, invokes the original namespace-sensitive `array_merge` with the outer tags and writes the outer definition before the inner one. That order matters if an override mutates another service or throws. Unsupported inputs, reference reads and active observers return control to the PHP loop before either setter. The original loop also works without the helper.

[Eight tests](tests/DecoratorTransferTest.php) and [integration checks](integration/di-decorator-transfer.php) cover collisions, nested decorators, packed, numeric and binary keys, references, invalid names, partial writes, object lifetime and namespace binding. Discarding retained entries in a separate build broke nine original and six new tests with and without preload.

PHP 8.5.6 and debug PHP 8.5.14 matched the reference on 2,247 DI tests, 4,974 assertions and the same ten skips. Local differential checks covered 1,024 generated graphs, 48 accessor traces and 40,000 direct comparisons including cursor and append positions. Each of six PHP-FPM workers handled twelve batches of 128 graphs. A controller check compared the generated PHP and 480 responses per backend over three cache layouts with and without preload.

### Decorator tag measurements

The [benchmark](benchmarks/di-decorator-transfer.php) times a complete pass over a fresh builder after one warmup. Setup and checks for the two tag maps and inner identity run outside the timer. It covers the default names, empty sources, retained tags, role tags, mixed maps, collisions, numeric keys and binary keys at 1, 6, 32, 128 and 1,024 entries.

```sh
python3 rust/tools/benchmark-json-controller.py --container-decorator-transfer --extension "$SYMFONY_RUST_TEST_EXTENSION" --rounds 31 --iterations 2048
python3 rust/tools/benchmark-json-controller.py --container-decorator-transfer --extension "$SYMFONY_RUST_TEST_EXTENSION" --rounds 31 --iterations 2048 --preload-compiler
```

On macOS arm64 with PHP 8.5.6, OPcache and 31 alternating rounds, the native median was lower than pinned PHP in all 40 cases in both modes. Reductions ranged from 2.48% to 87.06% without preload and 2.93% to 87.10% with the compiler preloaded. Times below are nanoseconds per pass.

| Tags | PHP | Native | PHP preloaded | Native preloaded |
| --- | ---: | ---: | ---: | ---: |
| Default list, 6 | 2,426 | 1,805 | 2,481 | 1,782 |
| Mixed, 32 | 3,256 | 2,667 | 3,243 | 2,659 |
| Roles, 128 | 2,972 | 2,688 | 2,964 | 2,653 |
| Collisions, 1,024 | 12,031 | 11,733 | 11,679 | 11,337 |
| All retained, 1,024 | 42,656 | 5,521 | 42,536 | 5,488 |
| Mixed, 1,024 | 34,080 | 22,080 | 33,430 | 21,816 |
| Binary, 1,024 | 32,007 | 20,009 | 31,538 | 19,634 |

An empty keep list previously paid for a call across the extension boundary. Bypassing it reduced all ten role and collision medians by 0.15% to 0.95% in a separate 45-round comparison. Against [the preceding extension](https://github.com/taciclei/symfony/commit/c221141adc44c784e74b0bd3bf7b9cc9cf59aa7e), 35 of 40 cases improved over 31 rounds without preload. The remaining medians increased for numeric keys at 1 entry (1.25%), mixed and binary maps at 6 (0.14% and 0.10%), roles and collisions at 128 (1.26% and 0.28%). These small changes varied across runs.

In separate preloaded PHP-FPM workers, each sample included the first pass of a request followed by repeated calls on fresh builders. Each column shows the median first and repeated times in nanoseconds over 121 samples after three warmups. The first three columns come from one run. The last two compare the previous and current extensions in a second run.

| Case | Pinned PHP | Checkout PHP | Native | Previous native | Native rerun |
| --- | ---: | ---: | ---: | ---: | ---: |
| Keep 1 | 19,333 / 2,443 | 20,458 / 2,519 | 20,541 / 2,099 | 18,084 / 2,099 | 17,208 / 2,112 |
| Mix 1 | 17,083 / 2,441 | 19,083 / 2,522 | 19,042 / 2,096 | 16,917 / 2,087 | 17,833 / 2,121 |
| Keep 6 | 12,583 / 2,678 | 14,625 / 2,757 | 13,666 / 2,172 | 14,500 / 2,332 | 13,875 / 2,202 |
| Mix 6 | 12,875 / 2,649 | 14,750 / 2,720 | 13,792 / 2,298 | 14,000 / 2,292 | 15,083 / 2,319 |
| Keep 64 | 14,500 / 5,292 | 16,209 / 5,430 | 13,333 / 3,070 | 15,167 / 4,903 | 13,291 / 3,070 |
| Mix 64 | 14,625 / 4,903 | 16,708 / 4,972 | 15,500 / 3,764 | 15,416 / 4,417 | 14,667 / 3,722 |
| Keep 1,024 | 59,167 / 44,020 | 61,542 / 44,270 | 22,333 / 8,167 | 62,250 / 43,646 | 21,959 / 8,208 |
| Mix 1,024 | 47,792 / 33,688 | 50,083 / 33,958 | 37,042 / 21,479 | 49,625 / 33,479 | 36,667 / 21,604 |

All eight repeated workloads improved against pinned PHP. Five first calls took longer, including both cases at 1 and 6 tags and the mixed case at 64. Both one-tag inputs retain the sole entry. First-call costs and application-level performance remain open.

## Service decorator order

[DecoratorServicePass](../src/Symfony/Component/DependencyInjection/Compiler/DecoratorServicePass.php) applies high priorities first.
Decorators with the same priority keep registration order.
The [Rust scheduler](src/dependency_injection/decorator_order.rs) shares the [stable priority sort](src/dependency_injection/ordering.rs) with compiler passes.
It compares signed priorities directly, including both integer limits.

If a service decorator is itself decorated, the outer wrapper may need to wait for tags.
For example, if `trace` decorates `cache`, and both `cache` and `page` decorate `title`, a high priority on `trace` cannot move role tags away from `cache` before `page` receives them.
Rust counts remaining decorators by target and releases waiting entries when the count reaches zero.
A released entry behind the current position runs in the next scan.
This preserves the original order of delayed entries without scanning the entire pending list after every release.
Unresolved cycles follow the completed entries in priority order.
For independent decorators the scheduler only sorts.

The [Zend bridge](src/zend_bridge.c) checks the builder, parameter bag, definitions and ordering tags before returning a list of IDs and the original objects.
A custom builder, parameter callback, explicit behavior tag parameter, ordering constraint or uncertain target lookup retains the PHP path.
A missing definition can still refer to an alias or a live service.
PHP keeps the original function resolution sites, alias writes, exception handling and calls to user code. Rust handles [decorator tag transfer](#decorator-tag-transfer) for ordinary tag maps.
The native result lasts only for the current pass.

The [argument scan](src/dependency_injection.rs) checks each live decorator again at the point where PHP would visit its children.
It skips unchanged trees and recognizes a plain first constructor reference to `.inner` when all other values can stay in place.
PHP creates the replacement reference with the resolved name and original invalid-reference behavior.
Custom passes, nested inner references, callbacks, argument aliases and noncanonical method calls retain the recursive traversal.

### Decorator validation

The [additional cases](tests/DecoratorOrderTest.php) exercise registration order after a deletion, integer limits, partial mutation on error, parameter and definition callbacks, tag constraints, nested tag transfer, inner references and repeated execution.
The [integration runner](tools/test-event-dispatcher-integrations.py) checks 33 native decisions, including rejection of uninitialized lazy objects without touching them.
A separate comparison covered every assignment of five decorators to those five IDs or a base service.
Three priority schedules produced 23,328 orders per preload mode. Each list matched the original PHP method, including object identity.

Two differential runs covered 9,600 order and tag scenarios and 9,600 argument scenarios.
They compared digests of the resulting definitions, aliases, diagnostics and callback records across the reference, PHP fallback and extension.
Release and debug PHP ran each backend with and without preload and tracing JIT.
Six namespace override scenarios checked function resolution across repeated calls.
Each reused FPM worker matched 19,200 order scenarios and 24 garbage collection checks across 12 requests.

The [catalog controller](integration/di-decorator-order.php) checks `page(trace(cache(Shop)))` after a compiler pass verifies the outer tag and the original inner ID.
Each runtime builds a cache and both load each moved file for 20 requests with container resets.
Reversing the priority order in an isolated build broke twelve original cases and four additional cases and stopped application compilation before cache generation.

### Decorator measurements

The [benchmark](benchmarks/di-decorator-order.php) builds fresh containers before each timed batch and verifies the resulting service chains afterwards.
The mixed workloads contain groups of four services, each with a base service and three decorators.
The chain wraps the preceding decorator 31 times.

```sh
python3 rust/tools/benchmark-json-controller.py --container-decorator-order --rounds 21 --iterations 1024
```

The command measures elapsed time without preload. A separate comparison measured user CPU time with and without preload.
The table reports median user CPU nanoseconds per pass on macOS arm64 with PHP 8.5.6 and OPcache, and percentage savings relative to pinned PHP.
The CPU comparison rotated pinned PHP (`42c5c3beed`), the previous extension (`dee8f69ba2`) and this extension over 21 rounds in fresh processes.
Each process ran a warmup and a timed batch of 1,024 passes for small cases, 32 for 32 services or 10 for 256 services.
The elapsed comparison alternated the order of pinned PHP and the extension without preload.

| Case | PHP ns | Previous ns | Current ns | CPU saved | CPU saved with preload | Elapsed saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| empty | 1023.4 | 1039.1 | 991.2 | 3.15% | -0.67% | -1.76% |
| plain | 1291.0 | 1207.0 | 1033.2 | 19.97% | 18.23% | 20.30% |
| child | 1484.4 | 1443.4 | 1043.9 | 29.67% | 33.17% | 36.43% |
| one | 7379.9 | 6988.3 | 4942.4 | 33.03% | 29.31% | 38.26% |
| tie | 13820.3 | 13268.6 | 8944.3 | 35.28% | 33.19% | 31.86% |
| reverse | 13595.7 | 13296.9 | 9145.5 | 32.73% | 29.78% | 34.31% |
| extremes | 13954.1 | 13623.0 | 9129.9 | 34.57% | 31.11% | 33.00% |
| inner | 8034.2 | 8085.9 | 5881.8 | 26.79% | 27.56% | 19.08% |
| nested | 20633.8 | 20922.9 | 14889.6 | 27.84% | 27.83% | 29.30% |
| alias | 6953.1 | 6630.9 | 4762.7 | 31.50% | 33.45% | 40.90% |
| ignored | 5232.4 | 5106.4 | 3002.0 | 42.63% | 43.14% | 46.33% |
| parameter | 8077.1 | 7996.1 | 7018.6 | 13.11% | 16.21% | 13.78% |
| custom | 8016.6 | 8524.4 | 7068.4 | 11.83% | 9.48% | 25.02% |
| constraint | 26035.2 | 26591.8 | 23793.9 | 8.61% | 6.19% | 10.11% |
| services | 6093.8 | 6125.0 | 2531.2 | 58.46% | 58.67% | 57.94% |
| mixed | 152531.2 | 155031.2 | 97937.5 | 35.79% | 34.91% | 40.52% |
| chain | 424593.8 | 422593.8 | 150187.5 | 64.63% | 64.40% | 58.53% |
| many | 1326200.0 | 1305300.0 | 782800.0 | 40.97% | 40.63% | 33.89% |

The first implementation only scheduled decorators.
The parameter, custom definition and ordering constraint cases used 0.78%, 4.63% and 6.54% more median user CPU than pinned PHP without preload.
Checking argument trees at the point of mutation reduced the cost of those cases, including on the PHP ordering path.
For 256 mixed services, user CPU fell by 40.03% without preload and 39.57% with preload relative to the previous extension.

The empty builder took 1.76% longer in the elapsed comparison and used 0.67% more user CPU with preload than pinned PHP.
A second comparison alternated fresh processes over 31 rounds of 4,096 passes for both the empty builder and a single ordinary definition.
It measured total CPU and elapsed time together. Median nanoseconds per pass follow.

| Case | Preload | PHP CPU | Current CPU | PHP elapsed | Current elapsed |
| --- | --- | ---: | ---: | ---: | ---: |
| empty | Off | 1200.0 | 1102.8 | 1207.0 | 1122.2 |
| plain | Off | 1387.2 | 1132.3 | 1402.8 | 1134.0 |
| empty | On | 1180.9 | 1075.2 | 1185.2 | 1080.3 |
| plain | On | 1385.3 | 1125.2 | 1402.6 | 1124.8 |

The longer samples favored the extension in both modes. The short empty case remains sensitive to host load.

### Compiling and running decorated controllers

A separate check built a fresh container with 16 public controllers, 16 repositories, 48 decorators, one unused service and 128 parameters.
Each repository receives three layers including two of equal priority.
The check verifies the order of all three layers, controller identity, parameter retention and removal of the unused definition.
The table reports median milliseconds per compilation over 21 rounds of 32 compilations.
Total CPU includes user and system time.

| Preload | PHP total CPU ms | Previous total CPU ms | Current total CPU ms | PHP elapsed ms | Previous elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Off | 10.101 | 8.803 | 8.774 | 12.404 | 10.683 | 10.705 |
| On | 10.130 | 8.826 | 8.723 | 11.471 | 10.463 | 10.016 |

Compiling the full container used 13.14% less total CPU than pinned PHP without preload and 13.89% less with preload.
Relative to the previous extension, CPU fell by 0.33% and 1.16% respectively. Elapsed time increased by 0.21% without preload and fell by 4.27% with preload.

The cached storefront ran 21 alternating rounds of 35 batches with 18 requests per batch, Doctrine ORM, SQLite and Twig.
The response digests, route cache checks and persisted data matched the reference.
The table shows median milliseconds per batch.

| Preload | PHP CPU ms | Current CPU ms | PHP elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: |
| Off | 4.871 | 4.392 | 4.920 | 4.448 |
| On | 5.324 | 4.853 | 6.583 | 6.211 |

The storefront reuses the compiled container, so these numbers measure the whole extension. The host also ran other workloads. Elapsed times varied substantially between batches.
The component performance and FrameworkBundle integration checks remain open.

## Tagged service locators

[ServiceLocatorTagPass](../src/Symfony/Component/DependencyInjection/Compiler/ServiceLocatorTagPass.php) converts the first argument of a tagged definition into a map of closures.
The [Rust cursor](src/dependency_injection/locator_tags.rs) starts at index zero.
When a reference occurs at the expected integer index, its service ID becomes the key.
A scalar at that position consumes the index and keeps the integer key.
Explicit string keys leave the next index unchanged.
After a gap all remaining keys stay literal.

For example, a reference to `repo` at index zero, an explicit `title` and a reference to `catalog` at index one give the keys `repo`, `title` and `catalog` in that order.
The [extension](src/dependency_injection.rs) returns one key per input, even for duplicates.
PHP creates every wrapper in input order, converts numeric string keys and keeps the last value at the first position of a repeated key.
It calls the original `ksort` only when the number of distinct keys equals the final index.

PHP handles the first wrapper autoload because it may change a later reference.
A separate autoloader probe changed the second ID before the first constructor ran. Both backends used the new ID.
Custom string conversions, wrapped values, aliases, nested definitions and tagged iterators retain the PHP traversal.
The [bridge](src/zend_bridge.c) also checks for untagged definitions with empty bindings and children that need no transformation.
A typed reference can pass that check here, while the binding pass still examines it.
All service objects and callbacks stay visible to Zend.

The [additional tests](tests/LocatorTagsTest.php) cover ordering, collisions, gaps, numeric keys, identity, callback effects, nested bindings and recovery after an error.
A [routed controller](integration/di-locator-tags.php) uses both a locator argument and a tagged locator.
A compiler pass checks the inherited keys before removal.
PHP and the extension each compile the application and each load the moved cache.
Across 20 requests per combination the controller checks shared identity, lazy creation and kernel reset.
The unused catalog entry stays available without constructing it.

An isolated build that kept all integer keys broke three original tests and four additional ones in both preload modes.
The compiled controller rejected that build before dumping the cache.
The correct build matched 9,600 CLI cases and six function overrides across the reference, PHP fallback and extension in release and debug builds, with and without preload and tracing JIT.
Each reused FPM worker matched 19,200 observations across 12 requests with 24 garbage collection checks.

### Locator tag measurements

The [benchmark](benchmarks/di-locator-tags.php) restores inputs before each pass and checks the resulting keys and wrapped values after each batch.
The mixed containers repeat plain services, arguments, child definitions, named entries, lists, wrappers, gaps and typed references.

```sh
python3 rust/tools/benchmark-json-controller.py --container-locator-tags --rounds 21 --iterations 1024
```

The command measures elapsed time without preload. A separate comparison measured user CPU time with and without preload.
The table reports median user CPU nanoseconds per pass on macOS arm64 with PHP 8.5.6 and OPcache, and percentage savings relative to pinned PHP.
The CPU comparison rotated pinned PHP (`42c5c3beed`), the previous extension (`3b16c8b847`) and this extension over 21 rounds in fresh processes.
Each process ran a warmup and a timed batch of 1,024 passes for individual definitions, 32 for 32 services or 10 for 256 services.
The elapsed comparison alternated the order of pinned PHP and the extension without preload.

| Case | PHP ns | Previous ns | Current ns | CPU saved | CPU saved with preload | Elapsed saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| empty | 2402.3 | 2396.5 | 859.4 | 64.23% | 63.62% | 65.86% |
| plain | 4207.0 | 4214.8 | 1316.4 | 68.71% | 70.25% | 82.06% |
| arguments | 7016.6 | 6689.5 | 1426.8 | 79.67% | 80.50% | 90.19% |
| child | 7813.5 | 7576.2 | 1483.4 | 81.01% | 81.57% | 88.26% |
| empty map | 10833.0 | 7561.5 | 6304.7 | 41.80% | 42.91% | 58.93% |
| pair | 15211.9 | 11479.5 | 9581.1 | 37.02% | 39.47% | 35.74% |
| strings | 14989.3 | 10965.8 | 9246.1 | 38.32% | 38.81% | 28.93% |
| typed | 18075.2 | 13745.1 | 11383.8 | 37.02% | 38.34% | 42.58% |
| collision | 16774.4 | 12703.1 | 10304.7 | 38.57% | 40.16% | 54.85% |
| gap | 16340.8 | 12634.8 | 10354.5 | 36.63% | 37.36% | 35.86% |
| scalar | 15775.4 | 12417.0 | 10152.3 | 35.64% | 37.45% | 41.19% |
| wrapped | 17224.6 | 12813.5 | 10526.4 | 38.89% | 39.00% | 25.70% |
| nested | 19262.7 | 12531.2 | 9244.1 | 52.01% | 52.23% | 56.09% |
| argument | 32469.7 | 23805.7 | 20987.3 | 35.36% | 35.90% | 48.54% |
| wide | 80877.0 | 70478.5 | 57811.5 | 28.52% | 30.27% | 28.62% |
| services | 146125.0 | 140625.0 | 17781.2 | 87.83% | 88.17% | 94.85% |
| mixed | 340656.2 | 256812.5 | 199687.5 | 41.38% | 43.56% | 31.84% |
| many | 2835900.0 | 2095600.0 | 1652800.0 | 41.72% | 42.28% | 47.59% |

All 18 cases used less median user CPU than both pinned PHP and the previous extension in this run.
For 256 mixed services the savings against the previous extension were 21.13% without preload and 22.32% with preload.

### Container and controller checks for tagged locators

A separate comparison compiled a fresh container with 16 public controllers, 16 tagged locators, 16 private repositories, an unused service and 128 parameters.
Each controller receives a locator for two repositories.
The probe checks array preservation, parameter and service removal, shared instances and each controller's repository.
The medians cover 21 rounds of 32 compilations.
Total CPU includes user and system time.
Elapsed time also includes delays due to other work on the host.

| Preload | PHP total CPU ms | Previous total CPU ms | Current total CPU ms | PHP elapsed ms | Previous elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Off | 8.182 | 7.474 | 7.371 | 8.878 | 8.286 | 7.858 |
| On | 8.323 | 7.596 | 7.506 | 17.813 | 15.754 | 15.563 |

Compiling the container took 9.92% less total CPU without preload and 9.81% less with preload than pinned PHP.
The difference from the previous extension was smaller at 1.38% and 1.18%, respectively.

The cached storefront ran 21 alternating rounds of 35 batches with 18 requests per batch, Doctrine ORM, SQLite and Twig.
The response digests, route cache checks and persisted data matched the reference.
The table shows median milliseconds per batch.

| Preload | PHP CPU ms | Current CPU ms | PHP elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: |
| Off | 5.003 | 4.772 | 5.161 | 5.060 |
| On | 5.512 | 5.067 | 6.947 | 6.455 |

The storefront reuses the compiled container, so these numbers measure the whole extension. The host also ran other workloads. Elapsed times varied substantially between batches.
The component performance and FrameworkBundle integration checks remain open.

## Service bindings

[ResolveBindingsPass](../src/Symfony/Component/DependencyInjection/Compiler/ResolveBindingsPass.php) reads the current bindings after previous compiler passes have run.
PHP tracks used and unused bindings, checks their values, resolves attributes and reflects the constructor, factory and method calls.
An explicit argument wins unless it is an empty string or an `AbstractArgument`.
PHP also preserves the interaction of `#[Autowire]` with the `container.ignore_attributes` tag.

For an eligible parameter the [Rust selector](src/dependency_injection/service_bindings.rs) looks up keys in this order.

1. Combine the normalized type with each name. Try the target first, then its parsed spelling and finally the parameter.
2. Try the same names without a type.
3. Try the class name alone when the exported type starts with a namespace separator.

For example, a target of `page_title` on `string $label` first checks `string $page_title`, `string $pageTitle` and `string $label`.
The selector compares bytes and skips duplicate lookups.
It strips leading namespace separators at type boundaries while retaining internal separators in qualified class names.
A single 512-byte buffer holds each candidate in turn. A longer key returns the lookup to PHP.
The [Zend bridge](src/zend_bridge.c) returns the selected object so a binding containing null is distinct from a missing binding.
The original code still accounts for use of a shared binding and reports unused keys with their source location.

The first use of each unqualified `preg_replace` and `substr` site runs in PHP, so a function defined between passes has the original resolution order.
Changed PCRE settings, outstanding PCRE errors, execution hooks and custom passes retain the PHP path.
No binding map or service object survives the call in Rust.

The selector also ran as an unchanged source file in a private offline Cargo example, with a Rust map providing the values.
All five unit tests and the standalone program passed without PHP or a Zend dependency.
No public crate is required.

The [definition scan](src/dependency_injection.rs) shares the traversal guards for positional arguments and factory classes.
A nested `TypedReference` can refer to a binding of the root service, even inside a definition with no bindings of its own.
The scan stops on these references, argument objects, child definitions in the arguments, indirect writes and method calls requiring normalization.
It also stops at a nested `NAN` so the boolean conversion in PHP can emit its warning.
This last case accounted for 100 differences in the initial comparison on PHP 8.5.

The [additional tests](tests/ServiceBindingsTest.php) cover binding precedence, explicit nulls, shared use, attribute handling, diagnostics, pass reuse and definitions that change during traversal.
The [application](integration/di-service-bindings.php) binds a catalog by class, a page title by a parsed target and the navigation through a method call.
A PHP compiler pass checks the resulting arguments.
Both runtimes build a container, move the generated file and serve 20 routed requests with a kernel reset after each response in each producer and consumer combination.
An isolated build that skipped the type-and-name keys failed ten original cases and three supplemental cases in both preload modes.
The application compilation also stopped on an unused binding in that build.
With the corrected extension the 2,247 original cases and 4,974 assertions matched the reference, including the same ten skips.
The comparison of 9,600 cases and six namespace override scenarios matched in 24 configurations spanning PHP and debug PHP, the pinned sources, the PHP fallback, the extension, preload and JIT.
Reused PHP-FPM workers matched 19,200 cases per backend in each preload mode.

### Service binding measurements

The [benchmark](benchmarks/di-service-bindings.php) checks the arguments and method calls after each batch.
It restores changed inputs for every iteration, including nested references.
The mixed workloads repeat plain arguments, class bindings, parsed names, method calls, plain definitions, factories, gaps and nested definitions.

```sh
python3 rust/tools/benchmark-json-controller.py --container-service-bindings --rounds 21 --iterations 1024
```

The table reports median user CPU nanoseconds per pass on macOS arm64 with PHP 8.5.6 and OPcache, and percentage savings relative to pinned PHP.
The CPU comparison rotated pinned PHP (`42c5c3beed`), the previous extension (`329fbf786a`) and this extension over 21 rounds in fresh processes.
Each process ran a warmup and a timed batch of 1,024 passes for individual definitions, 32 for 32 services or 10 for 256 services.
The elapsed comparison alternated the order of pinned PHP and the extension without preload.

| Case | PHP ns | Previous ns | Current ns | CPU saved | CPU saved with preload | Elapsed saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| empty | 2723.6 | 2743.2 | 1271.5 | 53.32% | 53.52% | 68.42% |
| plain | 4753.9 | 4821.3 | 1861.3 | 60.85% | 60.99% | 89.87% |
| arguments | 5649.4 | 5872.1 | 1902.3 | 66.33% | 68.42% | 88.31% |
| explicit | 10088.9 | 10075.2 | 6503.9 | 35.53% | 35.50% | 28.84% |
| class | 23111.3 | 22286.1 | 16815.4 | 27.24% | 28.72% | 30.27% |
| name | 22414.1 | 21531.2 | 19147.5 | 14.57% | 17.20% | 20.39% |
| typed | 23127.0 | 22199.2 | 17402.3 | 24.75% | 26.11% | -19.90% |
| target | 22216.8 | 21041.0 | 19389.6 | 12.73% | 16.27% | -7.62% |
| parsed | 22483.4 | 21400.4 | 19526.4 | 13.15% | 15.11% | 4.63% |
| variable | 23085.0 | 21719.7 | 19480.5 | 15.61% | 14.81% | 8.62% |
| gap | 23340.8 | 22480.5 | 17043.9 | 26.98% | 26.93% | 32.77% |
| calls | 37227.5 | 34109.4 | 26969.7 | 27.55% | 25.15% | 17.77% |
| factory | 21156.2 | 20513.7 | 15754.9 | 25.53% | 26.39% | 11.45% |
| child | 6437.5 | 6513.7 | 2063.5 | 67.95% | 67.55% | 89.70% |
| nested | 21284.2 | 20598.6 | 18644.5 | 12.40% | 10.36% | -10.08% |
| services | 101781.2 | 103250.0 | 21687.5 | 78.69% | 78.34% | 88.54% |
| mixed | 567625.0 | 540250.0 | 454062.5 | 20.01% | 21.60% | 18.74% |
| many | 4613200.0 | 4411600.0 | 3618500.0 | 21.56% | 20.31% | 21.08% |

All 18 cases used less median user CPU time than both pinned PHP and the preceding extension in both preload modes.
For 256 mixed services, the reduction relative to pinned PHP was 21.56% without preload and 20.31% with preload.
Relative to the preceding extension, the reductions were 17.98% and 16.83%.

The first elapsed comparison showed gains for 15 of 18 cases.
The typed binding, raw target and nested reference had slower medians on the shared host.
The repeat below ran 21 rounds of 4,096 passes, collecting elapsed and process CPU time in the same batch.
CPU includes user and system time.
Each number is a separate median.
The raw target used 15.71% less CPU, while its elapsed median was 0.66% higher.
For that case the median difference between elapsed and CPU time grew from 18.22 to 21.77 microseconds per pass.

| Case | PHP CPU µs | Current CPU µs | PHP elapsed µs | Current elapsed µs |
| --- | ---: | ---: | ---: | ---: |
| Typed binding | 22.72 | 17.02 | 46.68 | 35.97 |
| Raw target | 22.13 | 18.66 | 39.90 | 40.16 |
| Nested reference | 20.63 | 18.62 | 40.03 | 38.47 |

In a further 21 rounds of 16,384 passes for the raw target alone, the median CPU time went from 22.10 to 18.75 microseconds and the elapsed time from 37.40 to 30.76 microseconds.
Both comparisons include the target attribute lookup and the constructor pass.

### Container and controller checks for bindings

A separate comparison compiled a fresh container with 16 public controllers, 16 private repositories, an unused service and 128 parameters.
The controllers and repositories use bindings for their constructor arguments.
The probe checks array preservation, parameter and service removal, shared instances and each controller's repository.
The medians cover 21 rounds of 24 compilations.
Total CPU includes user and system time.
Elapsed time also includes delays due to other work on the host.

| Preload | PHP total CPU ms | Previous total CPU ms | Current total CPU ms | PHP elapsed ms | Previous elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Off | 5.884 | 5.656 | 5.611 | 17.871 | 16.120 | 16.957 |
| On | 5.974 | 5.672 | 5.630 | 30.142 | 25.995 | 28.726 |

The first comparison used 4.65% less CPU without preload and 5.76% less with preload than pinned PHP.
Compared with the previous extension, CPU fell 0.81% and 0.73% while elapsed time rose 5.19% and 10.50%.
The following repeat doubled the batch size to 48 fresh compilations in each of the 21 rounds.

| Preload | PHP total CPU ms | Previous total CPU ms | Current total CPU ms | PHP elapsed ms | Previous elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Off | 5.851 | 5.544 | 5.455 | 9.838 | 9.591 | 9.391 |
| On | 5.782 | 5.490 | 5.373 | 11.405 | 10.486 | 10.018 |

The cached [storefront](tools/test-cached-controller.py) passed four cache phases across four backend sequences with and without preload.
Doctrine ORM and Twig run in PHP with SQLite as the database.
Over 31 rounds of 61 batches, the median time for 18 requests changed from 9.489 to 9.111 ms without preload and from 13.418 to 14.384 ms with preload.
A cached request can reuse the compiled container, so those measurements cover the whole extension and cannot isolate this pass.

The preloaded median was 7.2% higher in this run. The extension was faster in 16 of the 31 paired rounds.
An additional timing attempt stopped on an unexpected route reload in the pinned PHP process.
The [clock rollover check](CONFIG.md#metadata-timestamps-during-a-clock-rollover) reproduced stale metadata on pinned PHP and passed on this branch with and without the extension in both preload modes.
The attempt did not record file timestamps, so the cause of that reload remains uncertain.

A new run measured total CPU and elapsed time around the same 18 requests in 21 rounds of 35 batches.
The responses, route cache checks and persisted data matched the original run.

| Preload | PHP CPU ms | Current CPU ms | PHP elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: |
| Off | 5.594 | 5.199 | 6.792 | 6.104 |
| On | 5.736 | 5.263 | 7.678 | 7.428 |

The host also ran other workloads. Elapsed times varied substantially between batches.
The component performance and FrameworkBundle integration checks remain open.

## Named service arguments

[ResolveNamedArgumentsPass](../src/Symfony/Component/DependencyInjection/Compiler/ResolveNamedArgumentsPass.php) resolves method calls in declaration order and the constructor last.
A factory or inherited constructor can change the signature.
PHP keeps the reflection lookup at the first string key in each call.

The [Rust selector](src/dependency_injection/named_arguments.rs) compares the bytes after the dollar sign with the parameter name.
It handles explicit integer positions, names and arrays bound to a variadic parameter.
The [adapter](src/dependency_injection.rs) writes two Zend arrays in input order.
Each assignment replaces both the key and the value at its target position.
The last assignment wins, including a numeric argument that replaces a named one.
Elements of a variadic array take consecutive positions regardless of their original keys.
A scalar bound to the same variadic parameter stays a single argument.

PHP releases the temporary pair before sorting, so the sorting calls can update the arrays in place.
The pass keeps PHP's rules for gaps, autowiring and restoring names.
Type keys still use PHP autoloading and `ProxyHelper::exportType()`.
Unknown names, abstract argument contexts, references, custom passes and unsupported signatures also keep their PHP paths.
An unsuccessful native lookup discards its temporary arrays before PHP processes the row.
The definition only receives new arguments after every row succeeds.

The [Zend bridge](src/zend_bridge.c) shares field checks with factory class resolution and reads a live user method only from an ordinary `ReflectionMethod`.
For positional arguments Rust checks for nested work, including argument objects, method calls, properties, factories and configurators.
A sparse method list may require rebuilding even if all argument keys are integers.
A direct `NAN` can make two otherwise identical arrays compare unequal.
Both cases return to PHP.
The pass checks the definition again after applying any changes.

### Named argument checks

[Ten new cases](tests/NamedArgumentsTest.php) exercise repeated positions, gaps, type keys, nested definitions, custom methods, factory signatures, context messages, references and errors.
The [integration runner](tools/test-event-dispatcher-integrations.py) checks 20 native decisions with and without preload.
The original DI suite ran 2,247 cases with 4,974 assertions and ten unchanged skips.
An isolated build assigning each unexpanded named argument to the first parameter caused one error and five failures in the original suite and three failures among the new cases in both preload modes.

The [catalog application](integration/di-named-arguments.php) compiles the kernel, event dispatcher, controller resolver, controller and catalog in a container.
The controller also receives named variadic arguments in a method call.
Each runtime builds a cache in a temporary directory.
The check moves the cache and removes the build directory before loading it in PHP and in the extension.
Each combination serves 20 routed requests, compares status and response body, terminates the kernel and resets the container.
The isolated build failed during compilation because the second constructor argument was missing.

The local comparison matched 9,600 inputs with two passes per input across pinned PHP, the PHP fallback and the extension on PHP 8.5.6 and a PHP 8.5.14 debug build.
It covered normal execution and tracing JIT, each with and without preload.
Six additional scenarios exercised namespaced sorting, list and autoload functions.
Reused FPM workers matched 19,200 inputs per backend and preload mode, with 24 garbage collection checks per worker.

### Named argument measurements

The [benchmark](benchmarks/di-named-arguments.php) measures the full pass on macOS arm64 with OPcache.
It restores changed argument lists or method calls inside the timed loop.
Container setup and result verification run outside that loop.
Every container includes the built-in service container.
The 32-service case uses positional arguments.
Mixed workloads repeat positional, named, variadic, typed, method, factory, gap and nested cases.

```sh
python3 rust/tools/benchmark-json-controller.py --container-named-arguments --rounds 21 --iterations 2048
```

The first implementation kept a reference to both arrays during sorting.
Releasing it first reduced median user CPU time for 15 of 16 comparisons over ten rounds.
The preloaded 32-service mixed case took 0.71% more CPU time in that comparison.
For the 256-service case, releasing the pair saved 3.91% without preload and 1.43% with preload.

The table compares median user CPU nanoseconds per pass without preload and the percentage saved relative to pinned PHP.
The CPU comparison rotated pinned PHP (`42c5c3beed`), the previous extension (`a845f821d0`) and this extension in fresh processes over 21 rounds.
Each process ran one warmup and one timed batch of 2,048 passes for single services, 64 for 32 services and 10 for 256.
The elapsed comparison alternated the order of pinned PHP and the current extension without preload.

| Case | PHP ns | Previous ns | Current ns | CPU saved | CPU saved with preload | Elapsed saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| empty | 2841.8 | 2750.5 | 879.4 | 69.05% | 71.28% | 71.44% |
| plain | 4983.4 | 5087.9 | 1322.8 | 73.46% | 74.46% | 77.00% |
| numeric | 6860.4 | 6581.1 | 1412.1 | 79.42% | 78.84% | 82.42% |
| sparse | 6356.4 | 6324.2 | 1401.4 | 77.95% | 78.14% | 82.36% |
| named | 10674.3 | 10693.8 | 6266.1 | 41.30% | 40.96% | 37.83% |
| gap | 9787.1 | 9731.0 | 7921.9 | 19.06% | 19.24% | 12.83% |
| auto | 9574.7 | 9489.7 | 7554.7 | 21.10% | 19.94% | 31.75% |
| mixed keys | 10726.6 | 10732.4 | 6494.1 | 39.46% | 39.07% | 47.73% |
| variadic | 11208.0 | 11042.0 | 6728.0 | 39.97% | 39.93% | 37.99% |
| typed | 15716.8 | 14800.3 | 10098.6 | 35.75% | 35.81% | 48.65% |
| calls | 13481.4 | 12485.8 | 6878.9 | 48.98% | 48.02% | 49.91% |
| factory | 12335.9 | 12350.6 | 7345.7 | 40.45% | 42.03% | 45.21% |
| child | 11548.3 | 11449.2 | 6330.1 | 45.19% | 44.29% | 47.85% |
| nested | 12718.8 | 12508.8 | 9181.6 | 27.81% | 26.87% | 26.55% |
| services | 121921.9 | 127468.8 | 17640.6 | 85.53% | 86.06% | 87.80% |
| mixed | 300421.9 | 290218.8 | 207265.6 | 31.01% | 30.15% | 42.68% |
| many | 2467800.0 | 2411600.0 | 1723100.0 | 30.18% | 29.11% | 34.57% |

All 17 workloads used less median user CPU time than pinned PHP and the previous extension in both preload modes.
For a single named constructor, the reduction relative to pinned PHP was 41.30% without preload and 40.96% with preload.
For 256 mixed services the corresponding reductions were 30.18% and 29.11%.
The typed case still calls the PHP type matcher and benefits from skipping redundant traversal of the resolved arguments.

### Container and controller checks for named arguments

A separate comparison compiled a fresh container with 16 public controllers, 16 private repositories, an unused service and 128 parameters.
The controllers and repositories use named constructor arguments.
The probe checks array preservation, parameter and service removal, shared instances and each controller's repository.
The medians cover 21 rounds of 48 compilations.
Total CPU includes user and system time.
Elapsed time also includes delays due to other work on the host.

| Preload | PHP total CPU ms | Previous total CPU ms | Current total CPU ms | PHP elapsed ms | Previous elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Off | 5.457 | 5.309 | 5.229 | 15.904 | 15.788 | 16.004 |
| On | 5.417 | 5.225 | 5.116 | 11.873 | 11.789 | 11.262 |

Compilation with the extension used 4.18% less total CPU time than pinned PHP without preload and 5.56% less with preload.
Elapsed time fell by 5.15% with preload but increased by 0.63% without it.
The host was running other validation processes at the time.
After the other local checks finished, another 21 rounds of 48 compilations without preload reduced median elapsed time from 5.801 to 5.651 ms relative to PHP.
This repeat used 4.65% less total CPU time and 2.60% less elapsed time than PHP.
The CPU reduction held in both runs. The elapsed difference without preload changed direction.

The cached [storefront](tools/test-cached-controller.py) passed four cache phases across four backend sequences with and without preload.
Doctrine ORM and Twig run in PHP with SQLite as the database.
Over 31 rounds of 61 batches, the median time for 18 requests changed from 4.716 to 4.182 ms without preload and from 10.021 to 8.597 ms with preload.
A cached request can reuse the compiled container, so those measurements cover the whole extension and cannot isolate this pass.

## Factory class resolution

[ResolveFactoryClassPass](../src/Symfony/Component/DependencyInjection/Compiler/ResolveFactoryClassPass.php) fills in the class of a factory such as `[null, 'create']` from the service definition.
The [Rust rule](src/dependency_injection/factory_class.rs) borrows the class and method, including empty strings and binary names.
It distinguishes a missing factory, an explicit receiver and a null receiver.
The [extension](src/dependency_injection.rs) returns `true` for an unchanged definition, a pair for PHP to apply with `setFactory()` or `null` to run the original PHP code.
Zend owns the PHP values throughout the call.

The [bridge](src/zend_bridge.c) checks the live fields of ordinary `Definition` and `ChildDefinition` objects.
Rust checks arguments, properties, method calls and the configurator for values that require PHP traversal.
The scan accepts scalars, ordinary service references and arrays up to 32 levels deep.
It stops at the first unsupported value.
Nested definitions and custom arguments require the outer factory to be updated before callbacks see it.
PHP keeps that order, the current service identifier in exceptions, exclusions, callable strings, expressions, overridden methods and observable calls.
PHP also handles references to array elements, unusual array cursors, sparse method lists and nonstandard change flags.

[Ten additional cases](tests/FactoryClassTest.php) cover resolution, error ordering, nested callbacks, references, overrides and warnings.
[Twenty direct checks](tools/test-event-dispatcher-integrations.py) cover the extension with and without preload.
The original DI suite ran 2,247 cases with 4,974 assertions and ten unchanged skips.
Swapping the class and method in an isolated build produced one error and five failures in the original suite and six failures among the ten new cases in each preload mode.
The [controller test](integration/di-factory-class.php) also rejected that build during compilation.
PHP and the extension each compile two controllers with shared and inline dependencies.
The test moves the generated file, removes the build directory and reloads both caches in both runtimes.
Each combination checks service identity across 20 resets.

A local comparison ran 9,600 cases with pinned PHP, the PHP fallback and the extension on PHP 8.5.6 and a PHP 8.5.14 debug build.
Results matched across both preload settings with and without tracing JIT.
Six additional scenarios checked calls to namespaced overrides of `str_contains()` and `str_starts_with()`.
Reused FPM workers matched across 19,200 cases per backend and preload setting.
The private Cargo example uses the same Rust rule for a factory without loading PHP.

### Factory class measurements

The [benchmark](benchmarks/di-factory-class.php) measures the entire pass with OPcache on macOS arm64.
Every container includes the built-in service container definition, even when there are no user services.
The timed loop restores `[null, 'make']` before each call for implicit factories, child definitions and nested factories.
Container construction and result checks run outside that loop.
The 32-service case uses plain definitions.
The mixed cases repeat eight kinds of services with plain definitions, implicit factories, service receivers, explicit factories, arguments, method calls, configurators and nested properties.

```sh
python3 rust/tools/benchmark-json-controller.py --container-factory-class --rounds 21 --iterations 4096
```

The table shows median user CPU nanoseconds per pass without preload and the percentage saved relative to pinned PHP.
The local CPU comparison rotated pinned PHP (`42c5c3beed`), the previous extension (`5306e15a02`) and this extension in fresh processes over 21 rounds.
Each process ran one warmup and one timed batch of 4,096 passes for individual cases, 128 for 32 definitions and 16 for 256.
The last column uses a separate comparison of elapsed time against pinned PHP without preload, alternating the order of the two processes.

| Case | PHP ns | Previous ns | Current ns | CPU saved | CPU saved with preload | Elapsed saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| empty | 1731.0 | 1760.5 | 688.7 | 60.21% | 61.99% | 72.31% |
| plain | 3245.6 | 3094.2 | 1030.0 | 68.26% | 65.84% | 76.25% |
| implicit | 4439.0 | 4389.9 | 1621.1 | 63.48% | 63.90% | 65.57% |
| explicit | 3823.7 | 3787.8 | 1123.0 | 70.63% | 72.45% | 73.00% |
| receiver | 4107.2 | 4074.2 | 1116.0 | 72.83% | 73.05% | 79.86% |
| function | 3769.3 | 3771.0 | 2878.2 | 23.64% | 25.09% | 35.41% |
| child | 5156.2 | 5165.0 | 1573.2 | 69.49% | 70.23% | 74.55% |
| arguments | 4872.3 | 5014.6 | 1143.8 | 76.52% | 76.56% | 82.85% |
| calls | 5319.3 | 4614.0 | 1115.0 | 79.04% | 80.66% | 86.16% |
| configurator | 3980.7 | 3936.0 | 1058.1 | 73.42% | 72.71% | 78.72% |
| inline | 6153.3 | 6147.2 | 3832.5 | 37.72% | 37.59% | 48.53% |
| property | 5999.3 | 6109.9 | 3409.4 | 43.17% | 40.94% | 45.35% |
| excluded | 1894.3 | 1797.6 | 844.0 | 55.45% | 55.15% | 66.71% |
| services | 49265.6 | 51507.8 | 11375.0 | 76.91% | 74.01% | 80.40% |
| mixed | 90984.4 | 89843.8 | 25265.6 | 72.23% | 70.52% | 79.20% |
| many | 756562.5 | 705000.0 | 214687.5 | 71.62% | 71.90% | 80.82% |

All 16 workloads used less median user CPU time than both comparison builds with and without preload.
For a single implicit factory the reduction relative to pinned PHP was 63.48% without preload and 63.90% with preload.
For 256 mixed services the corresponding reductions were 71.62% and 71.90%.
The function case processes a string in PHP and still benefits from checking the built-in definition in Rust.
These figures measure one pass during compilation.

### Container and controller checks for factories

A separate comparison compiled a fresh container with 16 public controllers, 16 private repositories, an unused service and 128 parameters.
The probe checks array preservation, parameter and service removal, shared instances and each controller's repository.
The medians cover 21 rounds of 16 compilations.
Total CPU includes user and system time.
Elapsed time also includes delays due to other work on the host.

| Preload | PHP total CPU ms | Previous total CPU ms | Current total CPU ms | PHP elapsed ms | Previous elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Off | 5.058 | 4.938 | 4.790 | 10.204 | 10.925 | 8.848 |
| On | 5.053 | 5.006 | 4.913 | 10.757 | 9.357 | 10.090 |

The first comparison used 5.31% less total CPU time than pinned PHP without preload and 2.77% less with preload.
Preloaded compilation used 1.86% less CPU time than the previous extension but took 7.83% longer by the clock.
A second comparison repeated all 21 rounds with the same binaries.
Without preload, total CPU time fell by 3.40% relative to pinned PHP and 1.13% relative to the previous extension.
With preload those reductions were 4.50% and 1.79%, and elapsed time fell by 13.29% and 2.88% respectively.
The preloaded elapsed comparison with the previous extension changed direction, so it does not establish a consistent wall time gain.

The cached [storefront](tools/test-cached-controller.py) passed four cache phases across four backend sequences with and without preload.
Doctrine ORM and Twig run in PHP with SQLite as the database.
Over 31 rounds of 61 batches, the median time for 18 requests changed from 6.615 to 6.039 ms without preload and from 9.566 to 8.510 ms with preload.
A cached request can reuse the compiled container, so those measurements cover the whole extension and cannot isolate this pass.

## Class resolution

[ResolveClassPass](../src/Symfony/Component/DependencyInjection/Compiler/ResolveClassPass.php) walks the parent chain before deciding whether the service identifier might supply a class name.
A child with an assigned class can still belong to a cycle.
The [Rust decision](src/dependency_injection/class_resolution.rs) considers only a missing class on a service with no errors that is not synthetic.
Both an empty string and the string `0` count as assigned.

The [Zend bridge](src/zend_bridge.c) checks the declaring class of `isSynthetic()`, `hasErrors()` and `getClass()`.
When all three come from `Definition`, it reads that class's private fields even if a child declares private fields with the same names.
It caches field offsets and the last method check within the request.
Each iteration reads the current values, so autoloading can change later definitions.
The bridge returns `null` when a getter is overridden, a field is uninitialized or indirect, the object needs lazy initialization or the execution environment observes calls.
PHP retains the short circuit order, the exact PCRE call and error state, reflection, exceptions and `setClass()`.

[Eight additional cases](tests/ClassResolutionTest.php) check callback order, shared definitions, deferred errors, cycles, binary names, lazy loading and PCRE state.
[Sixteen direct checks](tools/test-event-dispatcher-integrations.py) cover the boundary with and without preload.
The original DI suite has 2,247 cases and 4,974 assertions, including ten unchanged skips.
A separate build that reversed the class presence rule triggered 83 errors and 12 failures in the original suite and one error and five failures in the additional cases, with and without preload.
The final release and debug binaries were checked for a missing class, an assigned class and a child definition before testing.
The protected test files stayed unchanged.

A local comparison exercised 9,600 cases across pinned PHP, the PHP fallback and the extension on both PHP 8.5.6 and a debug build of PHP 8.5.14.
It compared the serialized results of two passes per case, with and without preload and tracing JIT.
Six additional scenarios covered namespaced functions and PCRE limits.
A reused FPM worker processed 12 requests of 1,600 cases and 24 collection checks per backend and preload setting.
The private Cargo example also calls the same eligibility function without PHP.

### Class resolution measurements

The [benchmark](benchmarks/di-class-resolution.php) times the full pass with OPcache enabled on macOS arm64.
The `resolve` case clears the class before every call and includes that write in the timing.
Other cases reuse definitions with stable results.
The `custom` case inherits the getters without replacing them.
The `children` case includes a parent and 31 children.
Each mixed group has three assigned classes, a synthetic definition, an identifier with dots, a deferred error, a class set to `0` and a child.
The class selector runs after parent traversal in every case.

```sh
python3 rust/tools/benchmark-json-controller.py --container-class-resolution --rounds 21 --iterations 16384
```

The first version only read exact `Definition` instances.
In seven preliminary rounds it took 3.48% more user CPU time for the children and 7.03% more for the inherited getters without preload.
With preload those increases were 3.11% and 7.85%.
Checking where the getters are declared lets both cases use the same Rust rule.

The table shows median user CPU nanoseconds per pass without preload, followed by the percentage of time saved relative to pinned PHP for each measurement.
A negative percentage indicates an increase.
The local CPU comparison rotated pinned PHP (`42c5c3beed`), the previous extension (`7855642f4c`) and this extension in fresh processes over 21 rounds.
Each process ran one warmup and one timed batch of 16,384 calls for individual cases, 512 for 32 definitions and 64 for 256.
The last column uses a separate comparison of elapsed time against pinned PHP without preload, alternating the order of the two processes.

| Case | PHP ns | Previous ns | Current ns | CPU saved | CPU saved with preload | Elapsed saved |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| empty | 296.6 | 296.4 | 289.6 | 2.35% | 1.89% | 4.32% |
| assigned | 570.6 | 573.6 | 452.8 | 20.65% | 20.07% | 18.60% |
| synthetic | 467.0 | 462.8 | 457.5 | 2.03% | 2.26% | 7.34% |
| error | 517.6 | 515.9 | 459.4 | 11.25% | 13.67% | 5.62% |
| dotted | 642.2 | 636.5 | 531.6 | 17.23% | 17.51% | 25.61% |
| falsey | 569.3 | 573.6 | 442.8 | 22.22% | 20.45% | 28.18% |
| resolve | 2617.4 | 2604.9 | 2511.3 | 4.06% | 4.89% | 2.60% |
| classes | 9431.6 | 9330.1 | 5892.6 | 37.52% | 36.22% | 48.25% |
| provided | 6138.7 | 6132.8 | 6041.0 | 1.59% | -0.62% | 9.47% |
| errors | 7808.6 | 7830.1 | 6046.9 | 22.56% | 22.69% | 30.07% |
| identifiers | 11937.5 | 11976.6 | 8738.3 | 26.80% | 29.25% | 23.92% |
| children | 11625.0 | 11677.7 | 7468.8 | 35.75% | 35.59% | 39.75% |
| custom | 9093.8 | 9103.5 | 5480.5 | 39.73% | 39.63% | 45.93% |
| mixed | 11156.2 | 11171.9 | 7021.5 | 37.06% | 36.21% | 39.67% |
| large | 85140.6 | 85312.5 | 50328.1 | 40.89% | 40.46% | 38.04% |

All 15 elapsed medians and all 15 user CPU medians without preload were below pinned PHP.
With preload the CPU median was lower for 14 cases.
The 256-service workload used 40.89% less user CPU without preload and 40.46% less with preload.
For the children and inherited getters the current version used less CPU in every one of the 21 rounds in either mode.

The exception was the preloaded group of 32 synthetic definitions.
Its median rose from 6.002 to 6.039 microseconds, a 0.62% increase despite winning 13 of the 21 paired rounds.
In a 12-round repeat with preload the current version took 2.95% longer and two alternative PHP branches took 2.71% and 4.37% longer than pinned PHP.
A longer run with preload used 4,096 passes per process and 20 rounds.
The same code then took 5.50% less time than pinned PHP and won 17 rounds.
Two further variants that combined the fallback expressions saved 4.96% and 0.54%.
We kept the explicit PHP fallback and treat the result for synthetic services as variable.

### Container and controller checks

A separate comparison compiled a fresh container with 16 public controllers, 16 private repositories, an unused service and 128 parameters.
The probe checks array preservation, parameter and service removal, shared instances and each controller's repository.
The medians cover 21 rounds of 16 compilations.
Total CPU includes user and system time.
Elapsed time also includes delays due to other work on the host.

| Preload | PHP total CPU ms | Previous total CPU ms | Current total CPU ms | PHP elapsed ms | Previous elapsed ms | Current elapsed ms |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Off | 5.033 | 4.952 | 4.916 | 5.384 | 5.555 | 5.269 |
| On | 5.095 | 4.936 | 4.976 | 5.984 | 5.652 | 5.684 |

Against pinned PHP the candidate reduced median total CPU time by 2.33% without preload and 2.35% with preload.
Elapsed medians fell by 2.15% and 5.03% respectively.
Against the preceding extension the preloaded compilation took 0.56% longer and used 0.81% more total CPU.
Without preload it took 5.15% less elapsed time and used 0.73% less total CPU.
Those results leave the whole compiler performance gate open.

The cached [storefront](tools/test-cached-controller.py) passed four cache phases across four backend sequences with and without preload.
Doctrine ORM and Twig run in PHP with SQLite as the database.
Over 31 rounds of 61 batches, the median time for 18 requests changed from 6.222 to 5.639 ms without preload and from 7.308 to 7.016 ms with preload.
A cached request can reuse the compiled container, so those measurements cover the whole extension and cannot isolate this pass.

## Build parameters and compiler logs

[RemoveBuildParametersPass](../src/Symfony/Component/DependencyInjection/Compiler/RemoveBuildParametersPass.php) removes parameters whose names start with a dot.
For example, `.container.dumper.inline_factories` configures the PHP dumper while `shop.name` remains a runtime parameter.
With array preservation enabled, a later pass can still resolve a placeholder such as `%.labels%`.

The [Rust selector](src/dependency_injection/build_parameters.rs) compares the first byte of each key and keeps the matching names in insertion order.
The [Zend bridge](src/zend_bridge.c) checks the two standard bag classes and the inherited `all()` implementation.
It borrows the current table only during the scan.
Only the matching names cross back into PHP.
It can skip reading the values entirely when no name matches.
Custom bags, uninitialized lazy objects, sparse tables and observed calls take the original path.

PHP reads the value from the original snapshot when its turn arrives.
In particular, an earlier removal can update a later reference.
The pass checks the live array policy at each step, records the value before calling `remove()` and logs only successful removals and preserved arrays.
A failed removal leaves the attempted entry visible to `getRemovedParameters()`.
The [kernel](../src/Symfony/Component/DependencyInjection/Kernel/KernelTrait.php) collects these options before dumping the container.

[ContainerBuilder](../src/Symfony/Component/DependencyInjection/ContainerBuilder.php) can send a plain message directly to the PHP compiler.
The [Rust check](src/dependency_injection.rs) recognizes the case-insensitive `env_` marker.
As in the original resolver, messages shorter than 38 bytes cannot contain a complete placeholder.
PHP binds the namespaced `stripos` call for the first long message.
Custom builders, overridden functions and possible placeholders still use the PHP resolver.
The compiler handles prefixes and multiline formatting.

[Ten additional tests](tests/BuildParametersTest.php) cover temporary values, metadata, mutation during logging and removal, exceptions and a compiled container.
Changing the prefix to an exclamation mark in an isolated build failed four original cases, including a PHP dumper test, and six of the first seven additional cases in both preload settings.
A final isolated build with both the wrong prefix and a wrong environment marker failed four original cases and five of ten additional cases in both modes.
An early version copied selected values and changed destructor order for a custom bag.
The new regression case failed on that version and passed with the final selector.

The complete DI suite matched the PHP reference across all 2,247 cases, including ten unchanged skips.
Each CLI run checked 4,800 cases with standard bags and 4,800 with custom callbacks, plus six namespace binding scenarios.
The checks covered PHP 8.5.6 and a debug build of PHP 8.5.14, with and without preload and tracing JIT.
An extra run compared the resulting logs for 8,192 messages containing mixed case, null bytes and line breaks.
Each PHP-FPM backend matched 19,200 observations across twelve requests in each preload mode.
PHPStan reported the same eight diagnostics in ContainerBuilder as in the reference.

### Build parameter measurements

Run the [benchmark](benchmarks/di-build-parameters.php) with the prepared test runtime and the release extension.

```sh
python3 rust/tools/benchmark-json-controller.py --container-build-parameters --rounds 21 --iterations 4096 --report-only
```

The table reports median user CPU time per pass in microseconds on macOS arm64 with PHP 8.5.6 and OPcache.
The separate CPU measurement rotated the three backends over 21 rounds.
Each batch used 32 containers with a compiler already initialized.
The timer includes removal and logging and excludes population of the bags.
Each round ran 128 small batches, 32 batches of 32 parameters and four batches of 256 parameters after one warmup batch.
The times compare pinned PHP (`42c5c3beed`), the previous extension (`1387360d9f`) and this version without preload.
Each percentage compares the extension to pinned PHP in the same mode.
The final column gives elapsed time reductions from the separate benchmark without preload.

| Bag | PHP | Previous | Current | CPU reduction | CPU reduction with preload | Elapsed reduction |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Empty bag | 0.250 | 0.251 | 0.232 | 7.05% | 7.34% | 13.16% |
| One runtime parameter | 0.298 | 0.298 | 0.232 | 22.03% | 20.15% | 21.88% |
| One removal | 1.269 | 1.272 | 1.172 | 7.60% | 8.37% | 12.90% |
| One preserved array | 1.172 | 1.170 | 0.880 | 24.89% | 25.90% | 33.03% |
| One runtime parameter and one removal | 1.370 | 1.370 | 1.194 | 12.83% | 13.62% | 11.31% |
| Binary names | 2.354 | 2.377 | 1.980 | 15.89% | 15.99% | 22.02% |
| 32 runtime parameters | 1.801 | 1.809 | 0.317 | 82.38% | 82.90% | 85.67% |
| One removal first in 32 | 3.327 | 3.302 | 1.737 | 47.78% | 46.83% | 55.33% |
| One removal last in 32 | 3.279 | 3.307 | 1.683 | 48.69% | 46.47% | 51.98% |
| Four removals in 32 | 6.163 | 6.185 | 4.176 | 32.25% | 31.34% | 17.41% |
| 32 preserved arrays | 28.908 | 29.143 | 17.859 | 38.22% | 36.49% | 39.21% |
| 32 removed arrays | 30.700 | 30.541 | 24.016 | 21.77% | 21.35% | 21.11% |
| 32 removed scalars | 30.033 | 29.824 | 24.321 | 19.02% | 19.27% | 21.03% |
| 256 runtime parameters | 12.531 | 12.469 | 0.898 | 92.83% | 93.06% | 94.58% |
| 32 removals in 256 | 46.008 | 45.406 | 29.211 | 36.51% | 37.40% | 42.92% |

Every CPU median was lower than both the reference and the previous extension.
Across the two preload settings the extension used less user CPU time than pinned PHP in at least 17 of 21 rounds per workload.
Among 256 parameters with 32 removals, median CPU time fell by 36.51% without preload and 37.40% with preload.
The elapsed measurements include delays while other processes shared the machine.

A separate compilation probe added 128 parameters to a container with 16 public controllers, 16 private repositories and one unused service.
It checked a preserved array, a removed scalar, a runtime value, the injected database parameter, shared controller identity and removal of the unused service.
Each backend compiled 16 new containers per round after warming up once.
The following medians cover `ContainerBuilder::compile()` in milliseconds across 21 rounds.

| Preload | PHP CPU | Previous CPU | Current CPU | PHP elapsed | Previous elapsed | Current elapsed |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Off | 3.871 | 3.749 | 3.732 | 18.175 | 19.051 | 17.538 |
| On | 3.814 | 3.644 | 3.666 | 11.773 | 10.280 | 11.702 |

Compared with pinned PHP, the current extension used 3.58% less user CPU time without preload and 3.88% less with preload.
Compared with the previous extension, the CPU median was slightly lower without preload and slightly higher with preload.
The preloaded elapsed median rose from 10.280 to 11.702 ms relative to that extension.
Those mixed results do not establish a gain for the full compiler over the preceding revision.

A repeat in the opposite preload order recorded both user and system CPU time around the same compilation.
CPU measurements include the calls to read the counters.
The following medians again use 21 rounds of 16 fresh containers and report milliseconds.

| Preload | PHP total CPU | Previous total CPU | Current total CPU | PHP elapsed | Previous elapsed | Current elapsed |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Off | 4.982 | 4.820 | 4.796 | 7.251 | 6.905 | 7.009 |
| On | 4.955 | 4.794 | 4.792 | 7.097 | 7.001 | 7.445 |

The repeat with preload used 3.28% less total CPU time than pinned PHP but took 4.91% longer to complete.
The median difference between elapsed and total CPU time was 2.251 ms for pinned PHP and 2.684 ms for the extension in that run.
The measurements leave the full component performance requirement open.

The [cached controller benchmark](benchmarks/cached-controller.php) uses Doctrine and Twig in PHP and compares the full extension with pinned PHP.
In 31 rounds of 61 batches, the median time for 18 requests changed from 7.907 to 7.223 ms without preload and from 16.258 to 15.767 ms with preload.
A warm request can reuse the container without running this pass.

## Compiler pass order

[PassConfig](../src/Symfony/Component/DependencyInjection/Compiler/PassConfig.php) starts the list with the merge pass.
It visits the five phases in the existing order.
The [Rust sorter](src/dependency_injection/ordering.rs) compares signed priorities only within the current phase.
A pass at the minimum priority before optimization therefore precedes a pass at the maximum priority during optimization.
Ties keep their registration order and repeated instances stay in the list.

The [adapter](src/dependency_injection.rs) reads the current lists on each call.
It keeps up to twelve priority groups on the stack, skips sorting groups already in order and borrows the lists until Zend has copied the object references.
The [Zend bridge](src/zend_bridge.c) follows the phase property reference left by `addPass()`.
For a single group it can reuse a packed array only if the cursor and the next append key match a fresh list.
Only layout offsets and function binding flags survive a call, and both reset on each request.

PHP resolves the namespaced `krsort` and `array_merge` calls on first use.
PHP also handles overridden getters, sparse or keyed lists, referenced entries and calls under an observer.
[Compiler](../src/Symfony/Component/DependencyInjection/Compiler/Compiler.php) still runs PHP callbacks with the live container.
A parameter set by a callback is visible to the next one.
Replacing a phase changes the next compilation while the current loop finishes its original list.

[Seven additional cases](tests/CompilerOrderTest.php) exercise priorities, mutations, exception cleanup, references, cursors, overrides and merge pass replacement.
The [integration check](tools/test-event-dispatcher-integrations.py) also calls the extension after `addPass()` and checks an uninitialized lazy object.
In an isolated build, sorting unordered groups in ascending order caused eight failures and one error in the original suite and three failures in the new cases in both preload modes.
The corrected build matched all 2,247 original DI cases, including 10 unchanged skips.
PHPStan reported the same pre-existing type mismatch for `setMergePass()` on the pinned and current sources.

The CLI comparison matched 6,336 lists and 12 combinations of namespace overrides across the PHP reference, the PHP adapter and the extension.
It ran with PHP 8.5.6 and a debug build of PHP 8.5.14, with and without preload and tracing JIT.
Reused PHP-FPM workers matched 12,672 lists per backend in each preload mode and released two cycles per request.

### Compiler pass order measurements

Run the [benchmark](benchmarks/di-compiler-order.php) against pinned PHP and the release extension with the prepared test runtime.

```sh
python3 rust/tools/benchmark-json-controller.py --container-compiler-order --rounds 21 --iterations 8000 --report-only
```

The table reports median user CPU time per call in microseconds on macOS arm64 with PHP 8.5.6 and OPcache.
In a separate CPU measurement, the three backends rotated over 21 rounds after ten warmup calls per case.
The loop count was 8,000 divided by one plus the number of complete groups of 16 added passes.
The times compare pinned PHP (`42c5c3beed`), the previous extension (`810d76a74b`) and this revision without preload.
Each percentage compares the current extension with pinned PHP in the same mode.
The last two rows include the PHP loop and callbacks that increment a counter.

| Workload | PHP | Previous extension | Current extension | Reduction | Reduction with preload |
| --- | ---: | ---: | ---: | ---: | ---: |
| Default configuration | 2.683 | 2.652 | 0.794 | 70.41% | 68.02% |
| Merge only | 1.476 | 1.461 | 0.240 | 83.73% | 83.53% |
| One added pass | 1.532 | 1.533 | 0.259 | 83.10% | 83.23% |
| Eight ascending priorities | 2.294 | 2.338 | 0.458 | 80.03% | 80.53% |
| 32 passes at one priority | 2.195 | 2.202 | 0.640 | 70.86% | 72.39% |
| 15 passes in five phases | 2.554 | 2.561 | 0.639 | 74.99% | 74.63% |
| 32 ascending priorities | 4.391 | 4.401 | 1.019 | 76.80% | 76.69% |
| 32 descending priorities | 3.933 | 3.874 | 0.993 | 74.76% | 75.28% |
| 32 mixed priorities | 4.901 | 4.992 | 1.247 | 74.56% | 76.34% |
| One phase with one pass | 0.301 | 0.300 | 0.190 | 37.00% | 36.99% |
| One phase with 32 passes and ties | 0.766 | 0.765 | 0.586 | 23.46% | 15.79% |
| One phase with 128 priorities | 13.622 | 13.820 | 3.006 | 77.93% | 77.47% |
| Run 32 callbacks plus merge | 6.141 | 6.125 | 3.997 | 34.91% | 36.15% |
| Run 128 callbacks plus merge | 26.005 | 25.976 | 15.713 | 39.58% | 40.69% |

All 14 CPU medians were lower than both earlier versions in each preload setting.
In the separate 21-round wall-clock run, median reductions from pinned PHP ranged from 6.34% to 88.95%.
These measurements cover repeated calls after PHP has bound the functions.

### Compiling a container with application services

A separate local probe compiled fresh containers with 16 public controllers, their 16 private repositories and one unused service.
A PHP compiler pass set a database parameter before optimization.
After each compilation, the probe retrieved every controller, checked shared identity and the injected database parameter, and checked removal of the unused service.
The timer covered only `ContainerBuilder::compile()`.
Each run used 21 rotating rounds of 25 new containers per backend after one warmup container.
The table gives medians in milliseconds per compilation for the same three revisions as above.

| Run | Preload | PHP CPU | Previous CPU | Current CPU | PHP elapsed | Previous elapsed | Current elapsed |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: |
| First | Off | 3.789 | 3.637 | 3.638 | 9.700 | 9.274 | 9.371 |
| First | On | 3.746 | 3.622 | 3.634 | 8.534 | 9.571 | 8.835 |
| Repeat | Off | 3.685 | 3.572 | 3.572 | 5.182 | 5.041 | 5.410 |
| Repeat | On | 3.694 | 3.570 | 3.540 | 5.649 | 5.558 | 5.647 |

The first preloaded run took 3.53% longer than pinned PHP in elapsed time despite using 3.01% less user CPU time.
With preload the repeat was within 0.04% of PHP, while the repeat without preload took 4.41% longer than PHP.
Other builds and tests shared the machine during these measurements.
The differences between the two extension revisions are small compared with the variation across rounds.
These results do not establish a speedup for full container compilation.

A third run recorded both user and system CPU time with `getrusage()` around the same operation.
The CPU counters bracket the wall timer and can include a few extra microseconds.
All entries are milliseconds per compilation.

| Preload | PHP total CPU | Current total CPU | PHP elapsed | Current elapsed |
| --- | ---: | ---: | ---: | ---: |
| Off | 4.622 | 4.498 | 4.617 | 4.492 |
| On | 4.514 | 4.337 | 4.510 | 4.331 |

The [cached controller benchmark](benchmarks/cached-controller.php) uses Doctrine and Twig in PHP and compares the full extension with pinned PHP.
In 31 rounds of 61 batches, the median time for 18 requests changed from 4.356 to 3.884 ms without preload and from 6.995 to 6.970 ms with preload.
A warm request can reuse the container without ordering compiler passes.

## Constructor and method argument validation

[CheckArgumentsValidityPass](../src/Symfony/Component/DependencyInjection/Compiler/CheckArgumentsValidityPass.php) checks the constructor and each method call separately.
For example, `[0 => $repository, 'format' => 'json']` is valid.
Reversing those two entries puts a positional argument after a named one.

The [Rust check](src/dependency_injection/argument_validity.rs) reads keys in declaration order.
A dense list already has consecutive integer keys starting at zero.
For mixed arrays, each numeric key must equal its position and precede all names.
Names use the byte ranges of the original expression, including bytes from `0x7f` through `0xff`.
The check borrows each name and never converts argument values.
It starts at zero for every method call.

The [extension](src/dependency_injection.rs) accepts an ordinary definition only after checking every list.
For an invalid or unusual list PHP runs the original loops, preserving error order, exception mode and the current service name.
PHP also handles overridden getters, lazy definitions, sparse arrays, names longer than 4,096 bytes and trailing newlines.
The [Zend bridge](src/zend_bridge.c) lets PHP bind the two namespaced `preg_match` calls on first use.
A function override, a pending PCRE error or a changed resource limit can require the original calls.
Each visit reads the current definition again.

[Six additional cases](tests/ArgumentValidityTest.php) cover argument references, multiple errors, changed definitions, positional keys after names, excluded services, overrides and PCRE state.
The [integration runner](tools/test-event-dispatcher-integrations.py) also checks the native entry point with a lazy definition and with preloaded classes.

An isolated build accepted positional arguments after names.
Three original cases and one additional case failed, with and without preload.
The corrected build matched all 2,247 original DI cases, including the 10 unchanged skips.
Local comparisons covered 5,392 inputs with pinned PHP, the PHP adapter and the extension, varying debug mode, JIT and preloading.
The comparison normalized the location of the PHP integer overflow warning for the largest index.
Each PHP-FPM backend also matched on 64,704 observations per preload setting and released two object cycles per request.

### Argument validation measurements

Run the [benchmark](benchmarks/di-argument-validity.php) with the prepared test runtime and release extension.

```sh
python3 rust/tools/benchmark-json-controller.py --container-argument-validity --rounds 21 --iterations 8000 --report-only
```

The table reports median user CPU time per pass in microseconds on macOS arm64 with PHP 8.5.6.
Each case uses eight service definitions except for the last row.
The three backends rotated over 21 rounds with 8,000 iterations divided by the number of definitions.
The times compare pinned PHP (`42c5c3beed`), the previous extension (`3711cbe678`) and this version without preload.
The percentages compare each mode with its own PHP reference.

| Input | PHP | Previous extension | Current extension | Reduction | Reduction with preload |
| --- | ---: | ---: | ---: | ---: | ---: |
| Empty | 4.082 | 3.991 | 3.259 | 20.16% | 21.85% |
| One positional argument | 4.987 | 4.866 | 3.358 | 32.66% | 38.63% |
| Four positional arguments | 8.054 | 7.895 | 3.410 | 57.66% | 57.10% |
| 64 positional arguments | 70.320 | 70.303 | 3.272 | 95.35% | 95.35% |
| Named arguments | 7.050 | 7.125 | 3.731 | 47.08% | 47.68% |
| Binary names | 5.514 | 5.456 | 3.460 | 37.25% | 39.57% |
| Mixed arguments | 10.442 | 10.333 | 3.571 | 65.80% | 66.09% |
| Empty method lists | 4.772 | 4.745 | 3.335 | 30.11% | 31.44% |
| Two method calls | 10.059 | 10.253 | 3.813 | 62.09% | 64.16% |
| 16 setters | 25.031 | 23.602 | 4.315 | 82.76% | 81.83% |
| Constructor and two calls | 15.998 | 16.187 | 4.433 | 72.29% | 72.85% |
| 128 definitions | 248.919 | 245.258 | 53.919 | 78.34% | 78.10% |

All 12 CPU medians were lower than both earlier versions in each preload setting.
In the separate 21-round wall-clock run the reductions from pinned PHP ranged from 21.51% to 96.01%.
These figures describe this compiler pass in isolation.
An application using a warm container can serve requests without running this pass.

The [cached controller benchmark](benchmarks/cached-controller.php) compares the complete extension against pinned PHP using Doctrine and Twig.
In 31 rounds of 61 batches, the median for 18 requests changed from 5.298 to 4.901 ms without preload and from 6.617 to 6.358 ms with preload.
The first run without preload stopped when pinned PHP loaded the routes during a warm request.
The same command completed on replay.
An independent check forced a [clock rollover](CONFIG.md#metadata-timestamps-during-a-clock-rollover) and reproduced the extra load on pinned PHP in both modes.
The current PHP adapter and extension reused the cache in all four configurations.
The original failure lacked timestamps, so its exact cause remains unknown.

## Service reference validation

[CheckReferenceValidityPass](../src/Symfony/Component/DependencyInjection/Compiler/CheckReferenceValidityPass.php) checks whether a reference points to an abstract service. PHP still visits the root definitions in order, skips excluded services and records the current service ID. The [Rust traversal](src/dependency_injection/reference_validity.rs) can skip a synthetic or abstract definition only at the root. An inline definition with the same flags still needs its references checked.

For ordinary definitions, the extension reads the arguments and properties in place. It looks up each ordinary or typed reference in the current definition map. A concrete target passes. A missing entry also passes this specific check. Symfony handles missing services and alias resolution separately. On an abstract target, PHP resumes the original traversal and reports the first error with the correct source and target IDs.

The traversal stops before calling user code. It hands custom classes, lazy objects, PHP references, sparse arrays and arrays nested more than 32 levels deep back to PHP. The PHP pass still invokes argument wrappers and preserves method call normalization and factory or configurator changes. Its recursive calls can use Rust on ordinary subtrees. Subclasses of the pass keep their own traversal. There is no stored result between visits.

[Six additional tests](tests/ReferenceValidityTest.php) cover changes to targets and references, numeric names, aliases, nested definitions, user callbacks and inherited passes. The [integration checks](tools/test-event-dispatcher-integrations.py) include the depth limit, a lazy definition and a target made abstract between calls.

In an isolated build, accepting abstract targets failed one original test and five of the six new tests in both preload modes. The correct build matched all 2,247 original DependencyInjection cases with 4,974 assertions and ten unchanged skips. Each of 24 CLI runs compared 3,914 cases across pinned PHP, the PHP fallback and the extension on regular and debug PHP, with and without JIT and preload.

Each PHP-FPM worker processed 46,968 observations and 24 garbage collection checks over 12 requests per preload mode, including errors on abstract targets. The first measurement script reused a variable still referenced by the preceding array. That kept a reference alive on all three backends. Running the collection check in its own function released both the container and the reference without changing any Symfony test. All three output digests matched the CLI reference.

### Reference validation measurements

Run the [benchmark](benchmarks/di-reference-validity.php) with the prepared test runtime and release extension.

```sh
python3 rust/tools/benchmark-json-controller.py --container-reference-validity --rounds 31 --iterations 8000 --report-only
```

The table reports median user CPU nanoseconds per pass on macOS arm64 with PHP 8.5.6. The three backends rotated over 21 rounds. Each row compares pinned Symfony (`42c5c3beed`), the previous extension (`3323df352e`) and the new build without preload. The last two columns compare the new build to pinned PHP in the corresponding preload mode.

In addition to the built-in container definition, each prepared container holds one target and eight source definitions for 2,000 passes per round, or 128 mixed source definitions for 125 passes. The timer excludes container construction.

| Sources | PHP | Previous extension | Current extension | Reduction | Reduction with preload |
| --- | ---: | ---: | ---: | ---: | ---: |
| No arguments | 14,261 | 14,112 | 3,552 | 75.10% | 75.46% |
| Scalars | 17,585 | 17,444 | 3,920 | 77.71% | 78.16% |
| One reference | 20,510 | 20,244 | 3,714 | 81.89% | 81.66% |
| Typed reference | 20,495 | 20,348 | 3,878 | 81.08% | 81.88% |
| Missing reference | 18,236 | 18,334 | 3,744 | 79.47% | 79.46% |
| Alias | 18,386 | 18,346 | 3,790 | 79.39% | 79.44% |
| Nested arguments | 76,354 | 74,665 | 6,646 | 91.30% | 91.37% |
| Properties | 35,193 | 34,982 | 4,658 | 86.76% | 86.63% |
| Method calls | 40,350 | 38,004 | 14,434 | 64.23% | 63.74% |
| Factory | 24,994 | 24,802 | 16,132 | 35.46% | 33.97% |
| Iterator | 38,283 | 37,470 | 19,352 | 49.45% | 47.62% |
| Inline definition | 44,270 | 43,643 | 16,804 | 62.04% | 62.12% |
| 128 mixed sources | 482,544 | 472,944 | 128,560 | 73.36% | 73.27% |

All thirteen CPU medians improved against pinned Symfony and the previous extension with and without preload. The pass over 128 mixed sources used 73.36% less CPU time than pinned PHP without preload and 73.27% less with preload.

The command above measured elapsed time for 1,000 small passes or 62 mixed passes per round. All thirteen medians improved against pinned PHP, by 33.86% to 91.99%. On 128 mixed sources the median fell from 563.411 to 145.485 µs (74.18%), with lower extension time in 30 of 31 rounds. A second sample of 11 rounds at 16,000 iterations also measured lower medians on all thirteen cases.

The [cached storefront](tools/test-cached-controller.py) matched across cold, warm, edit and reuse phases, with and without preload. In the [MVC benchmark](tools/benchmark-cached-controller.py), a round contained 61 sequences of 18 requests. Across 31 rounds, the median per sequence fell from 6.365 to 5.833 ms without preload (8.36%) and from 7.195 to 6.742 ms with preload (6.29%). The extension was faster in 22 rounds in each mode. The benchmark checks responses, persisted Doctrine data and cache digests. It measures the complete extension, including the other components. These runs overlapped other validation work.

## Definition and tag validation

[CheckDefinitionValidityPass](../src/Symfony/Component/DependencyInjection/Compiler/CheckDefinitionValidityPass.php) asks the [Rust validator](src/dependency_injection/validity.rs) how to proceed for each service. It reads the current definition on each visit. An earlier call to `resolveEnvPlaceholders()` can change a later service.

| Rust decision | PHP result | Next step |
| --- | --- | --- |
| `Finished` | `false` | Continue to the next definition. A service with deferred errors also takes this branch. |
| `PublicName` | `true` | Check the public service name through the live container. |
| `Php` | `null` | Execute the original checks in their original order, including any diagnostics. |

A synthetic service must be public. Concrete services need a class unless they have the locator tag or qualify for the anonymous factory exception. Rust recognizes the PHP false values for a class name, including the string `"0"`. PHP retains the factory pattern, class autoloading and the error messages.

For ordinary definitions, Rust walks the tag lists and attribute maps without copying them. Scalar and null leaves are valid. A value requiring PHP handling returns control to the original pass, which can report the service, tag and full nested path. The same fallback covers custom definitions, lazy objects, observers, unsupported array layouts and attribute nesting beyond 32 levels. Zend retains all objects and arrays. The extension caches only the layout of the standard definition within the request.

### Definition validation checks

[Six new tests](tests/DefinitionValidityTest.php) exercise deferred errors, changes during public name resolution, a removed locator tag, tag references, custom accessors and deep maps. The [integration runner](tools/test-event-dispatcher-integrations.py) checks 192 combinations of class name and service flags, the [preload state](integration/definition-validity-preload.php) and an uninitialized lazy object.

An isolated version of the Rust validator treated failed tag checks as finished. It failed three original DI cases and three new tests in both preload modes. The correct build matched the reference across the 2,247 original DI cases with 4,974 assertions and ten unchanged skips. Each of 24 CLI runs compared 3,923 cases across pinned PHP, the PHP fallback and the extension using regular and debug builds, JIT and preload. Two malformed inputs raised type errors whose caller directory and line number were normalized for comparison. Each PHP-FPM backend processed 47,076 observations across 12 requests per preload mode and released the container and deferred callback cycles in 24 collection checks.

### Definition validation measurements

Run the [benchmark](benchmarks/di-definition-validity.php) with the prepared test runtime and release extension.

```sh
python3 rust/tools/benchmark-json-controller.py --container-definition-validity --rounds 11 --iterations 16000 --report-only
```

The table reports median user CPU nanoseconds per complete validation pass on macOS arm64 with PHP 8.5.6. Each of 21 rounds rotated pinned Symfony (`42c5c3beed`), the previous extension (`44d6a8d344`) and the new build. The time columns use warm OPcache without preload. Each reduction compares against pinned PHP in the same mode.

The pass runs on a prepared container with the built-in service container definition and eight additional services for 2,000 passes per round. The final row uses 128 additional services and 125 passes per round. Container construction is outside the timed section.

| Definitions | PHP | Previous extension | Current extension | Reduction | Reduction with preload |
| --- | ---: | ---: | ---: | ---: | ---: |
| Private services | 3,756 | 3,770 | 1,094 | 70.89% | 71.78% |
| Public services | 5,600 | 5,542 | 2,802 | 49.97% | 46.98% |
| Abstract services | 3,036 | 3,051 | 1,080 | 64.40% | 66.15% |
| Synthetic services | 5,509 | 5,590 | 2,882 | 47.68% | 49.86% |
| Classless locators | 5,556 | 5,592 | 1,439 | 74.10% | 73.77% |
| Deferred errors | 1,473 | 1,485 | 1,044 | 29.09% | 27.43% |
| Scalar tags | 5,770 | 5,792 | 1,316 | 77.19% | 76.64% |
| Nested tags | 9,446 | 9,477 | 1,558 | 83.50% | 82.78% |
| Multiple tags with lists | 11,396 | 11,112 | 1,973 | 82.69% | 82.25% |
| Mixed services | 5,490 | 5,464 | 1,719 | 68.69% | 69.48% |
| 128 mixed services | 88,584 | 88,688 | 22,384 | 74.73% | 74.81% |

All eleven CPU medians improved against pinned Symfony and the previous extension with and without preload. A pass over 128 mixed services used 74.73% less CPU time than pinned PHP without preload and 74.81% less with preload.

The first elapsed-time run overlapped the validation suites. Its medians varied considerably from CPU time, so the follow-up used `--rounds 31 --iterations 32000` after the other suites finished. All eleven elapsed medians improved, with reductions of 31.91% to 84.36%. The 128-service pass fell from 101.610 to 24.809 µs (75.58%) and was faster in all 31 rounds.

The [MVC benchmark](tools/benchmark-cached-controller.py) compares the complete extension with PHP. Each round checks responses, cache digests and persisted data in the Doctrine, Twig and SQLite storefront. In 31 rounds of 61 sequences of 18 requests, the median per sequence fell from 7.268 to 6.616 ms without preload (8.98%, 22 of 31 rounds) and from 7.130 to 6.200 ms with preload (13.05%, 25 of 31 rounds). Both series overlapped other work.

The first preloaded run stopped on an unexpected route reload. A separate experiment reproduced the same failure on pinned PHP, the PHP fallback and the extension by delaying the clock read after the metadata write until the next second. The cache can subtract a second from the timestamp and mark the routes newer than the metadata. The failed sample did not record timestamps, so its exact cause is unknown. The complete rerun passed with the original zero-reload check. The [cold, warm, edit and reuse checks](tools/test-cached-controller.py) also passed in both preload modes.

## Attribute autoconfiguration

[RegisterAutoconfigureAttributesPass](../src/Symfony/Component/DependencyInjection/Compiler/RegisterAutoconfigureAttributesPass.php) and [AttributeAutoconfigurationPass](../src/Symfony/Component/DependencyInjection/Compiler/AttributeAutoconfigurationPass.php) share the [Rust selection rules](src/dependency_injection/attribute_targets.rs). The two passes treat abstract definitions differently.

1. Both filters require autoconfiguration and respect `container.ignore_attributes`. The recursive pass skips an abstract service unless it carries `container.excluded`. Zend reads current property values each time. Custom definitions and lazy objects keep their PHP method calls.
2. PHP reflects the callback. For callbacks with a third parameter, Rust selects the eligible sites using four bits in class, method, property and parameter order. A lone `Reflector` selects all four. In a union, only explicit site names count. PHP retains the order of callbacks and reports invalid signatures.
3. PHP checks the per-pass map first. On a miss for an already loaded class, Rust searches the requested name, canonical name and parents in that order. It stops at the first entry, including an empty list. Zend inserts missing keys in reverse order so a hit on `Root` for `Alias` of `Leaf extends Parent` adds `Parent, Leaf, Alias`. It copies shared arrays before writing and converts integer-string keys as PHP does.

The bridge stores no PHP callables or definitions between calls. PHP handles autoloading, instantiates attributes and calls user code. Unsupported values, observers, interfaces, traits and paths needing more than 32 pending entries use PHP. The first matching call at each namespaced function site stays in PHP so early and late overrides keep their usual binding. Resolving an alias can bind `class_exists` before the first call to `get_parent_class`.

### Attribute checks

[Eight additional tests](tests/AttributeTargetsTest.php) cover reflector unions, successive containers, callback order, numeric aliases, copy-on-write arrays, autoload misses, user-defined accessors and live tags. The [integration runner](tools/test-event-dispatcher-integrations.py) checks the four functions directly and compares [namespace overrides](integration/attribute-target-functions.php) with and without [preloading](integration/attribute-target-preload.php).

An isolated build omitted parameters from the lone `Reflector` case. The original DI suite still passed. The new test using two successive containers caught this error in both modes. A separate prototype that kept an integer-string alias as a string failed the array key check.

The reference, PHP fallback and extension agreed on 2,227 cases per CLI run across release and debug PHP with JIT and preload independently enabled or disabled. A separate 336-case comparison exercised references, numeric aliases and hierarchies up to 70 classes deep. In each preload mode a PHP-FPM worker per backend served 12 requests with 26,724 observations and 24 collection checks.

### Attribute measurements

Run the [benchmark](benchmarks/di-attribute-targets.php) with the prepared test runtime and release extension.

```sh
python3 rust/tools/benchmark-json-controller.py --container-attribute-targets --rounds 11 --iterations 16000 --report-only
```

The table reports median user CPU nanoseconds per operation on macOS arm64 with PHP 8.5.6. Each of 21 rounds rotated pinned Symfony (`42c5c3beed`), the previous extension (`3681b3bcfa`) and the current build. The time columns use warm OPcache without preload. Each reduction compares against pinned PHP in the same mode. Rounds used 16,000 operations or 800 passes for the final two rows. The lookup cases restore the initial map for each call. The complete pass builds a fresh container, registers one annotated service and runs four callbacks.

| Operation | PHP | Previous extension | Current extension | Reduction | Reduction with preload |
| --- | ---: | ---: | ---: | ---: | ---: |
| Autoconfiguration disabled | 117 | 118 | 95 | 18.99% | 19.68% |
| Eligible definition | 191 | 173 | 117 | 38.51% | 36.95% |
| Ignored definition | 175 | 179 | 128 | 26.50% | 31.13% |
| Parent configurator | 1,011 | 1,015 | 517 | 48.82% | 48.58% |
| Alias of a child class | 1,404 | 1,413 | 604 | 56.95% | 57.45% |
| Unmatched hierarchy | 1,149 | 1,149 | 488 | 57.54% | 57.41% |
| Class callback | 3,547 | 3,553 | 3,072 | 13.41% | 13.33% |
| Method and parameter union | 4,214 | 4,215 | 3,600 | 14.56% | 14.07% |
| All four targets | 4,212 | 4,223 | 3,494 | 17.05% | 16.73% |
| Walk 32 ignored services | 55,656 | 54,126 | 49,414 | 11.22% | 8.15% |
| Complete pass | 49,936 | 51,051 | 47,311 | 5.26% | 6.05% |

All eleven CPU medians improved against both pinned PHP and the previous extension in both modes. The complete pass used 5.26% less CPU time than pinned PHP without preload and 6.05% less with preload.

A first elapsed-time comparison during concurrent validation improved ten cases. The complete pass took 4.25% longer. The follow-up ran after the other local suites finished, using `--rounds 31 --iterations 32000` for 1,600 full passes per round. All eleven elapsed medians improved, from 2.54% for the complete pass to 57.83% for an alias lookup. The complete pass fell from 54.669 to 53.281 µs and was faster in 21 of 31 rounds. The smaller end-to-end difference is sensitive to concurrent load.

The cached MVC storefront with Doctrine ORM, Twig and SQLite produced identical responses, cache digests and persisted data. In 31 rounds of 61 sequences of 18 requests, median elapsed time per sequence fell from 4.847 to 4.369 ms without preload (9.86%, 26 of 31 rounds) and from 5.252 to 4.962 ms with preload (5.52%, 22 of 31 rounds). These figures cover the complete extension. The preloaded run overlapped other local checks.

## Autoconfiguration rules and tag order

[ResolveInstanceofConditionalsPass](../src/Symfony/Component/DependencyInjection/Compiler/ResolveInstanceofConditionalsPass.php) applies matching rules in registration order. It adds tags in a different order. The [Rust module](src/dependency_injection/autoconfiguration.rs) keeps these two decisions separate.

1. PHP keeps the original unresolved rules and exact class match. It asks the container for reflection information, including when a custom builder overrides that lookup.
2. The extension inspects the interfaces and parents of an already linked class without invoking an autoloader. Rust folds ASCII letters in type names and looks up the current registration positions. It sorts and deduplicates positions so discovering the same rule twice only applies it once. Separate rules registered under aliases keep their own positions. PHP retains the existing per-pass cache and clears it in the original finally block.
3. Zend groups each automatic definition into a one-element list. PHP validates the explicit rules and appends them in order. It still clones the definitions, merges bindings and calls, and invokes application code for lazy attributes.
4. For tag precedence, Rust sorts by the sum of parent and interface counts, with the original position as the second key. PHP traverses this order backwards. More specific types go first, and the last registration wins a tie.

For example, if the rules are registered as `right, parent, base, left` with depths `1, 2, 0, 1`, the definitions retain that registration order. Tags are read as `parent, left, right, base`.

Only indices and temporary name buffers live in Rust. Zend keeps the PHP values visible to the garbage collector. The bridge falls back for unavailable classes, unsupported table layouts, active observers or overridden functions. The first eligible calls in PHP let the engine bind the functions at their original call sites. The two lowercase operations in the parent and interface loops can bind at different times.

### Autoconfiguration checks

[Five additional tests](tests/AutoconfigurationRulesTest.php) cover aliases, registration order, sparse maps, exact matches for missing classes, tag specificity, reuse of the compiler pass and the validation order of explicit rules. The [integration runner](tools/test-event-dispatcher-integrations.py) checks all three extension functions directly and exercises [PHP overrides](integration/autoconfiguration-functions.php) before and after the first pass, with and without [preload](integration/autoconfiguration-preload.php).

An isolated build reversed the tag sort. It failed eight original DI tests and one new test in both preload modes. The correct build retained the ten original skips across 2,247 DI tests. The reference, PHP fallback and native extension agreed on 3,764 cases per CLI run with release and debug PHP, including JIT and preload combinations. Each PHP-FPM worker served 12 requests with 45,168 observations and 24 object collection checks in total, both with and without preload.

### Autoconfiguration measurements

Run the [benchmark](benchmarks/di-autoconfiguration.php) after preparing the test runtime and building the release extension.

```sh
python3 rust/tools/benchmark-json-controller.py --container-autoconfiguration --rounds 11 --iterations 16000 --report-only
```

Median user CPU time in nanoseconds per operation on macOS arm64 with PHP 8.5.6 follows. Each of 21 rounds rotated the pinned Symfony source (`42c5c3beed`), the previous extension (`0d5bcf3c8b`) and the new build. The three time columns use warm OPcache without preload. The reductions compare against pinned PHP in each mode. The selection measurements clear the pass cache before every lookup. Each round used 16,000 iterations per operation or 400 fresh containers for the full pass, with two services and eight rules per container.

| Operation | PHP | Previous extension | Current extension | Reduction | Reduction with preload |
| --- | ---: | ---: | ---: | ---: | ---: |
| Group an empty map | 328 | 328 | 212 | 35.44% | 34.50% |
| One interface | 3,028 | 3,045 | 2,381 | 21.35% | 21.59% |
| Unrelated class | 2,355 | 2,339 | 2,065 | 12.31% | 12.17% |
| Parent and interfaces | 3,359 | 3,349 | 2,549 | 24.11% | 23.82% |
| Aliases of one interface | 3,501 | 3,493 | 2,652 | 24.26% | 23.67% |
| Many matches | 3,953 | 3,939 | 3,060 | 22.58% | 22.48% |
| Unresolved types | 3,371 | 3,371 | 2,600 | 22.87% | 23.32% |
| Group one rule | 513 | 512 | 327 | 36.20% | 37.12% |
| Group eight rules | 1,278 | 1,283 | 702 | 45.09% | 45.85% |
| Include explicit rules | 4,672 | 4,637 | 4,015 | 14.06% | 13.35% |
| Complete pass | 98,828 | 94,602 | 89,902 | 9.03% | 9.52% |

All eleven medians fell against both pinned PHP and the previous extension with and without preload. The complete pass used 9.03% less CPU time than pinned PHP without preload and 9.52% less with preload.

The command above measured a 7.65% reduction in median elapsed time for the complete pass. All eleven elapsed medians improved, with reductions from 2.36% to 63.19% under concurrent load. A short smoke run with only ten containers per round had shown a slower full pass. The longer comparison includes both the cost of building the container and the work of applying its rules.

The cached MVC application with Doctrine ORM, Twig and SQLite produced identical responses, cache digests and persisted data. Over 31 rounds of 61 sequences of 18 requests, the median time per sequence fell from 5.782 to 5.519 ms without preload (4.55%, 24 of 31 rounds) and from 6.968 to 6.497 ms with preload (6.76%, 20 of 31 rounds). These measurements cover the complete extension. The preloaded run overlapped the local validation suites.

## Autowiring types and named aliases

[AutowirePass](../src/Symfony/Component/DependencyInjection/Compiler/AutowirePass.php) uses the [Rust autowiring rules](src/dependency_injection/autowiring.rs) to filter composite hints, parse service aliases and find a common target. [Target](../src/Symfony/Component/DependencyInjection/Attribute/Target.php) uses the same byte rules for the parsed argument name.

| Input | Result |
| --- | --- |
| `Writer\|Reader\|int\|null` | `Reader\|Writer` |
| `Z\|(Y&X)\|Z\|bool` | `(Y&X)\|Z\|Z` |
| `Vendor\Reader $defaultClient` | Service type and argument name at the original capture indices |
| `special-client` | `specialClient` |
| `10\|2` | PHP compares the numeric strings |

The outer union takes precedence when filtering. Rust preserves duplicate types and keeps each intersection inside a union intact. It borrows an unchanged string or a single remaining name. It also preserves bytes above ASCII, including names that are invalid UTF-8. The first eligible call at each PHP site still binds the original functions. A namespace override, nonstandard PCRE limits or a pending regex error can require the PHP code.

Exact service IDs keep priority. The native lookup checks the current alias table for a common direct target and reuses a buffer for named IDs. An absent alias or different targets send the original list to PHP. The existing [alias traversal](#service-alias-resolution) handles chains without an extra visited set. PHP handles cycles, custom builders, alias subclasses, late name resolution, reflection, excluded services and creation of the typed reference. No application object is retained by Rust between calls.

### Autowiring checks

[Eight additional cases](tests/AutowiringTypesTest.php) exercise attributes, named intersections, byte boundaries, scalar filtering, alias changes, cycles and builder overrides. The [integration runner](tools/test-event-dispatcher-integrations.py) checks the native entry points directly and runs [namespaced functions](integration/autowiring-functions.php) before and after the first call with and without [preload](integration/autowiring-preload.php).

The PHP reference, fallback and release extension agreed on 17,314 observations in each of 24 CLI runs using release and debug PHP, with JIT and preload enabled separately and together. In PHP-FPM, each worker handled 12 requests with the same 17,314 cases and two object collection checks per request. The results matched across all three backends, both with and without preload.

An isolated build that lowercased the letter after each separator broke five original DI cases and three additional cases in both preload modes. The correct build retained the 10 baseline skips in the 2,247 DI cases.

### Autowiring measurements

Run the [benchmark](benchmarks/di-autowiring.php) from the repository root after preparing the test runtime and building the release extension.

```sh
python3 rust/tools/benchmark-json-controller.py --container-autowiring --rounds 11 --iterations 16000 --report-only
```

The table reports median user CPU time in nanoseconds per operation on macOS arm64 with PHP 8.5.6. Each of 21 rounds rotated the pinned PHP source (`42c5c3beed`), the previous extension (`7f8f1162e7`) and this build. The time columns use warm OPcache without preload. Both percentages compare against pinned PHP in the corresponding mode. Each round ran 16,000 operations per case except the final row, which created 800 fresh containers and ran the complete pass on a consumer with an intersection type.

| Operation | PHP | Previous extension | Current extension | Reduction | Reduction with preload |
| --- | ---: | ---: | ---: | ---: | ---: |
| Plain target | 409 | 409 | 130 | 68.28% | 67.79% |
| Dashed target | 674 | 674 | 295 | 56.28% | 56.95% |
| Binary target | 619 | 606 | 259 | 58.21% | 57.72% |
| Class alias | 826 | 827 | 441 | 46.64% | 48.45% |
| Named alias | 999 | 995 | 894 | 10.49% | 10.93% |
| Invalid alias | 290 | 289 | 220 | 24.06% | 24.47% |
| Unknown class | 687 | 687 | 442 | 35.75% | 35.87% |
| Union | 4,062 | 3,885 | 2,833 | 30.25% | 29.04% |
| Intersection | 4,077 | 3,892 | 2,859 | 29.88% | 27.63% |
| Nullable with scalar alternatives | 3,732 | 3,286 | 2,632 | 29.50% | 29.70% |
| Parsed target lookup | 6,010 | 5,370 | 4,057 | 32.49% | 31.42% |
| 33 aliases | 12,486 | 12,486 | 1,358 | 89.13% | 89.24% |
| Complete pass | 63,401 | 62,656 | 61,820 | 2.49% | 1.67% |

All 13 median CPU times improved over both pinned PHP and the preceding extension in both modes. The full pass took 2.49% less CPU time than pinned PHP without preload and 1.67% less with preload. A preliminary run had shown a 0.76% increase against the previous extension for the preloaded full pass. Longer runs of 2,750 passes per round and the final build both showed reductions. The pass includes container setup and reflection, so its gain is smaller than the gain for an individual lookup.

The command above measured lower elapsed time for all 13 cases over 11 alternating rounds, with reductions from 7.81% to 89.21%. The 33-hop case measures a direct call to the alias resolver. The complete pass measured a 7.81% reduction in elapsed time.

The cached MVC benchmark covers the complete extension. Each sample included 61 sequences of 18 requests, with identical responses, cache digests and persisted state. With other validation jobs finished, median elapsed time fell from 4.471 to 4.006 ms without preload (10.40%, 30 of 31 rounds) and from 4.489 to 4.145 ms with preload (7.68%, 29 of 31 rounds). An earlier 21-round run under load showed a 6.90% reduction without preload and a 3.27% increase with preload. The cached workload does not isolate the compiler pass.

## Invalid references

[ResolveInvalidReferencesPass](../src/Symfony/Component/DependencyInjection/Compiler/ResolveInvalidReferencesPass.php) processes constructor arguments, properties and method calls. The [Rust traversal](src/dependency_injection.rs) reads the current definition and alias maps on every invocation. A reference to an excluded definition counts as missing. A registered alias counts as available even if its target will need further resolution. A nullable decorated inner service only changes the result for a missing reference.

The [decision rules](src/dependency_injection/invalid.rs) use the original location of each entry. For example, a missing service with `IGNORE_ON_INVALID_REFERENCE` can remove a whole method call or a single item in a collection passed to that method.

| Location | Effect of ignoring a reference |
| --- | --- |
| Positional constructor argument | Keep the position with `null` |
| Property or value directly inside its array | Omit the property |
| Method argument | Omit the call |
| Item in a deeper collection | Remove only the item |

Zend retains ownership of the input values and duplicates an array on its first change. Only arrays that started with consecutive numeric keys are reindexed. Removing a final element can leave an old append index even when the surviving keys are consecutive. The [boundary tests](tests/InvalidReferencesTest.php) check that the next append uses the same index as PHP. The first list lets PHP bind its namespaced `array_values` call. The pass can then skip untouched empty definitions when the built-in function is active.

The helper returns an array on success, `false` to propagate the existing ignore exception and `null` to let PHP process the original array. This preserves application overrides, PHP references, lazy objects, argument wrappers and registration of typed runtime errors. Arrays at depth 48 and deeper use PHP recursion. Execution observers also retain PHP dispatch.

All 804 local cases agreed across 24 CLI runs covering pinned PHP, the PHP adapter and the extension with release and debug PHP, JIT and preload on and off. Reused PHP-FPM workers agreed on 9,648 observations per mode and preload setting. Each worker also released two cycles per request. A separate deterministic comparison exercised 1,200 combinations of sparse arrays, numeric and string keys and nested lists.

### Invalid reference measurements

Run the [complete pass benchmark](benchmarks/container-invalid.php) with the prepared test runtime and release extension.

```sh
python3 rust/tools/benchmark-json-controller.py --container-invalid --iterations 1300 --rounds 11 --report-only
```

Each iteration reinstalls the original inputs before running the pass. The wide case uses a quarter of the iterations. A separate local run on macOS arm64 with PHP 8.5.6 rotated pinned PHP (`42c5c3beed`), the preceding extension (`9d7bfad91e`) and this revision over 21 rounds. Times below are median user CPU nanoseconds per iteration without preload. Both reductions use pinned PHP with the corresponding preload setting.

| Case | PHP | Previous extension | Current extension | Reduction | Reduction with preload |
| --- | ---: | ---: | ---: | ---: | ---: |
| Empty definition | 2,786 | 2,724 | 1,622 | 41.77% | 42.09% |
| One live service | 5,162 | 5,048 | 3,224 | 37.54% | 37.72% |
| Sixteen live references | 15,413 | 14,909 | 4,016 | 73.94% | 73.43% |
| Aliases | 13,514 | 13,692 | 3,643 | 73.04% | 72.53% |
| Nullable arguments | 15,515 | 15,131 | 3,975 | 74.38% | 74.37% |
| Ignored arguments | 17,321 | 16,989 | 4,060 | 76.56% | 75.78% |
| Properties | 13,699 | 13,251 | 3,868 | 71.76% | 71.33% |
| Method calls | 30,165 | 25,621 | 5,965 | 80.23% | 80.45% |
| Nested collections | 34,921 | 34,195 | 6,590 | 81.13% | 80.60% |
| Sparse collections | 27,403 | 26,518 | 5,840 | 78.69% | 78.42% |
| Wide collection | 202,483 | 199,237 | 26,126 | 87.10% | 86.97% |

All 16 wall-clock medians were lower than pinned PHP in two runs of 11 rounds. The reductions ranged from 36.74% to 88.27% in the first run and 39.04% to 88.56% in the second. The first prototype took 8.16% more CPU time for the empty case. The current version skips the three empty traversals when it can prove that the arrays need no normalization.

The [cached MVC pilot](tools/benchmark-cached-controller.py) ran 21 rounds of 41 batches with 18 requests per batch. Median wall time went from 4.918 ms to 4.423 ms without preload and from 5.271 ms to 4.869 ms with preload. The pilot measures the entire extension under concurrent machine load. Compare the backends within this run. A warm container has already completed the compiler pass.

## Service alias resolution

[ContainerBuilder](../src/Symfony/Component/DependencyInjection/ContainerBuilder.php) and [ResolveReferencesToAliasesPass](../src/Symfony/Component/DependencyInjection/Compiler/ResolveReferencesToAliasesPass.php) share a [Rust traversal](src/dependency_injection/aliases.rs). It follows the current alias table and detects cycles with Brent's algorithm. One checkpoint suffices for the entire chain. The [adapter](src/dependency_injection.rs) borrows ordinary alias fields during a single call. The [bridge](src/zend_bridge.c) caches class layouts per request and leaves every service, alias and reference under Zend ownership.

| Caller | Successful result | When PHP takes over |
| --- | --- | --- |
| `findDefinition()` | The original definition object | A missing target returns its terminal ID to `getDefinition()`, preserving the exception and its trace arguments. Direct requests with no alias use a single PHP definition lookup. |
| Reference compiler pass | The terminal ID, even if the target is missing | A deprecated first alias can invoke application code that changes the graph. PHP performs the notice and reads the alias again. |

Both paths defer to PHP for cycles, custom builders or alias objects, lazy objects and execution observers. The builder reports the cyclic suffix. The compiler retains the path from the first reference, including PHP integer array keys. Rewriting references and preserving public and deprecated alias metadata remain in PHP. No result survives across calls, so replacing a target or registering a definition under an existing alias takes effect immediately.

### Alias checks

[Nine additional tests](tests/DefinitionAliasTest.php) cover 1,024 links, map updates, numeric-looking keys, missing targets, object identity, callbacks and cycle collection. The [integration runner](tools/test-event-dispatcher-integrations.py) checks both native entry points. An isolated build that accepted a cyclic target failed three original cases and the new caller-specific path test, with and without preload.

Local CLI comparisons matched 1,024 observations across 24 runs combining pinned PHP, the PHP adapters and the extension, JIT and preload settings, and PHP 8.5.6 and PHP 8.5.14 debug. These comparisons included exception arguments with `zend.exception_ignore_args=0`. Separate runs reset lazy alias objects for 96 builder lookups and 96 reference rewrites per backend. PHP-FPM matched 12,288 observations across twelve requests per configuration and released both aliases and definitions in 24 cycle checks per worker.

Both PHP builds matched the original DI suite with 2,247 cases, 4,974 assertions and ten unchanged optional skips. Release checks matched 783 Config, 2,806 HttpKernel and 204 lifecycle cases. Scoped PHPStan checks reported the same eight diagnostics as the reference versions of the two files.

### Alias measurements

Run the [alias benchmark](benchmarks/container-aliases.php) with the prepared test runtime and release extension.

```sh
python3 rust/tools/benchmark-json-controller.py --container-aliases --iterations 9600 --rounds 11 --report-only
```

All sixteen local wall-clock medians were lower than pinned PHP at `42c5c3beed` on macOS arm64. A second measurement rotated pinned PHP, the preceding extension at `ece67b52ec` and the updated build over 21 rounds, with and without preload. Each round used 9,200 successful lookups per case, 2,300 failing lookups or 184 passes. The table shows median user CPU nanoseconds without preload and reductions against the corresponding pinned PHP baseline. Pass measurements include reinstalling the aliases and 24 references before each run.

| Case | PHP | Previous extension | Current extension | Reduction | Reduction with preload |
| --- | ---: | ---: | ---: | ---: | ---: |
| Direct PHP lookup | 74 | 74 | 63 | 14.71% | 15.10% |
| One alias | 144 | 144 | 68 | 52.82% | 52.89% |
| 64 aliases | 4,388 | 4,381 | 705 | 83.93% | 83.87% |
| Missing service without aliases | 428 | 427 | 425 | 0.81% | 0.81% |
| Twelve aliases to a missing service | 1,347 | 1,346 | 622 | 53.79% | 53.69% |
| Pass with direct references | 5,380 | 5,386 | 5,087 | 5.45% | 5.56% |
| Pass with six aliases | 32,141 | 32,120 | 12,625 | 60.72% | 60.76% |
| Pass with 32 aliases | 131,022 | 130,951 | 34,217 | 73.88% | 73.84% |

Differences below 1% for direct misses can fall within timing noise. The first prototype retraced aliases on missing targets and increased CPU time by 13.5% for a twelve-link miss. Returning the terminal ID removed the second traversal. The direct lookup gain comes from the PHP adapter avoiding a redundant read.

The [cached MVC pilot](tools/benchmark-cached-controller.py) measured 18 requests per batch over 21 rounds of 41 batches. Median wall time for the complete extension went from 1.579 ms to 1.393 ms without preload and from 1.558 ms to 1.408 ms with preload. The pilot uses a compiled container and measures the extension as a whole.

## Child definition inheritance

[ResolveChildDefinitionsPass](../src/Symfony/Component/DependencyInjection/Compiler/ResolveChildDefinitionsPass.php) fetches live parent definitions and resolves ancestor chains in PHP. It invokes the [Rust merge](src/dependency_injection.rs) on the new definition after applying child flags and before appending method calls. The [argument selector](src/dependency_injection/inheritance.rs) applies the following rules in child registration order.

| Child key | Argument operation |
| --- | --- |
| Integer or numeric string, including `01`, `.5` or `1e2` | Append at the parent's next free position |
| `index_` followed by a signed decimal integer | Replace that position, even when the existing value is null |
| Other name | Write by name without moving existing entries |

A later replacement can address an earlier append. Properties always keep their own keys. The [Zend bridge](src/zend_bridge.c) stages changes in separate arrays and publishes both together. Zend keeps the array cursor, next free position, reference counts and object lifetimes. A failed attempt discards both copies before the original PHP loops run. For example, if an earlier assignment changes a PHP reference and a later replacement throws, PHP still performs the earlier assignment.

The native path handles the standard definition classes. Subclasses with custom getters, unusual integer casts such as `index_1tail`, missing positions, writes through references, observers and potentially observable destruction on write stay in PHP. The first use of each namespaced string or numeric function runs at its original PHP call site. The bridge tracks those bindings per request. A child with only positional arguments leaves the prefix and substring functions unbound.

### Inheritance checks

[Nine additional tests](tests/DefinitionInheritanceTest.php) cover sparse arrays, integer conversion, named values, references, exception messages, overrides, multiple generations and cycles. The [integration runner](tools/test-event-dispatcher-integrations.py) verifies both a native merge and a discarded partial result. In a separate build, recognizing only uppercase `INDEX_` failed five new cases and three original cases in `ResolveChildDefinitionsPassTest`, including multiple inheritance.

Local comparisons matched 1,602 observations in each combination of backend, JIT and preload. Eight namespace binding scenarios covered functions defined before use, after a numeric argument, after a named argument and after an indexed replacement. PHP-FPM workers matched 19,224 observations per configuration over twelve requests and released 24 object cycles per worker. A separate check matched PHP for 813,623 generated keys on PHP 8.5.6 and PHP 8.5.14 debug.

The complete DependencyInjection suite matched on both PHP builds with 2,247 cases, 4,974 assertions and ten unchanged optional skips. Release checks also matched on 783 Config, 2,806 HttpKernel and 195 lifecycle cases.

### Inheritance measurements

The [benchmark](benchmarks/container-inheritance.php) reinstalls a child and runs the full compiler pass on a two-service container. The combined cases perform one append, one indexed replacement, one named assignment and one property write per position.

```sh
python3 rust/tools/benchmark-json-controller.py --container-inheritance --iterations 1400 --rounds 11 --report-only
```

All twelve wall-clock medians were lower than PHP at `42c5c3beed` on a local macOS arm64 machine. The empty child difference was below 1% and can fall within measurement noise. A separate run rotated pinned PHP, the previous extension at `7d889c7576` and this build for 21 rounds. Each round used 1,400 iterations per case and 280 for the largest case. The table shows median user CPU nanoseconds per pass without preload and the reduction against the corresponding PHP baseline in each mode.

| Case | PHP | Previous extension | Current extension | Reduction | Reduction with preload |
| --- | ---: | ---: | ---: | ---: | ---: |
| Empty child | 4,656 | 4,643 | 4,552 | 2.22% | 0.85% |
| One append | 4,774 | 4,771 | 4,639 | 2.81% | 1.96% |
| One replacement | 4,831 | 4,844 | 4,634 | 4.08% | 2.97% |
| Twelve replacements | 6,361 | 6,360 | 5,125 | 19.43% | 18.63% |
| Sparse arguments and properties | 5,746 | 5,755 | 5,185 | 9.77% | 9.15% |
| Twelve combined positions | 10,109 | 10,120 | 6,850 | 32.24% | 31.64% |
| 64 combined positions | 31,761 | 31,779 | 15,621 | 50.82% | 50.87% |

The [cached MVC pilot](tools/benchmark-cached-controller.py) measured 18 requests per batch over 21 rounds of 41 batches. The complete extension reduced median wall time from 1.595 ms to 1.436 ms without preload and from 1.679 ms to 1.508 ms with preload. Warm requests use a compiled container, so this result measures the whole extension independently of the inheritance change.

## Container serialization

Symfony uses serialized service definitions to identify service locators during compilation. The [Rust selector](src/dependency_injection/export.rs) returns a borrowed property name or skips the field. It strips the visibility prefix through the last NUL byte. The [adapter](src/dependency_injection.rs) visits properties in PHP order and creates an output table only when there is a retained field.

| PHP source | Fields selected |
| --- | --- |
| [Definition](../src/Symfony/Component/DependencyInjection/Definition.php) and child definitions | Truthy values, with the rule reversed for `shared` |
| [Reference](../src/Symfony/Component/DependencyInjection/Reference.php) and typed references | All values except the integer default of 1 for `invalidBehavior` |
| [Alias](../src/Symfony/Component/DependencyInjection/Alias.php) | Truthy values |
| [ArgumentTrait](../src/Symfony/Component/DependencyInjection/Argument/ArgumentTrait.php) | Everything except null, including false and zero |

The [bridge](src/zend_bridge.c) lets PHP bind namespaced string functions on first use. Its per-request cache holds only function identities, with space for sixteen trait imports. Extra imports, local overrides, observers, non-dense property tables, integer keys and potentially observable conversions can fall back to PHP. Zend copies the values and retains objects. PHP owns the serialized bytes, reference graph, cycle collection and restoration of defaults.

### Serialization checks

[Eight additional tests](tests/DefinitionExportTest.php) cover inherited properties, hidden fields with identical names, nulls, binary names, object identity, cycles and a real locator with the reference ID `.service_locator.8GFqhVm`. The [integration runner](tools/test-event-dispatcher-integrations.py) exercises the four extension functions directly. An isolated build that filtered `shared` like other properties failed two additional tests and the original `RegisterServiceSubscribersPassTest::testSubscribe` and `KernelTest::testShutdownFlagInDumpedContainer` in both preload modes.

Local comparisons matched 1,177 observations per backend and mode across CLI runs with JIT and preload on and off. Six early, partial and late function binding scenarios also matched. PHP-FPM workers agreed on 14,124 observations across twelve requests per configuration and released all 24 cycles per worker. The DI suite matched on PHP 8.5.6 and PHP 8.5.14 debug with 2,247 cases, 4,974 assertions and ten unchanged optional skips. Release runs also matched on 783 Config, 2,806 HttpKernel and 186 lifecycle cases.

### Serialization measurements

Run the [serialization benchmark](benchmarks/container-export.php) with the prepared test runtime and release extension.

```sh
python3 rust/tools/benchmark-json-controller.py --container-export --iterations 5100 --rounds 11 --report-only
```

All 40 wall-clock medians were lower on the local macOS arm64 machine against PHP at `42c5c3beed`. A second measurement rotated pinned PHP, the previous extension at `5e34eb856a` and this build for 21 rounds. Each round used 4,100 iterations per object and 410 for the graph and locator. The table reports median user CPU nanoseconds per warm operation.

| Operation | PHP | Previous extension | Current extension | Current with preload |
| --- | ---: | ---: | ---: | ---: |
| Select a configured service's fields | 1,336 | 1,343 | 369 | 367 |
| Serialize that service | 2,489 | 2,490 | 1,244 | 1,230 |
| Serialize a typed reference | 517 | 518 | 356 | 355 |
| Serialize an empty alias | 150 | 149 | 146 | 145 |
| Serialize the graph | 9,420 | 9,400 | 5,168 | 5,188 |
| Register a locator for twelve services | 8,951 | 8,966 | 6,783 | 6,824 |

All 40 CPU medians were lower than both baselines in both modes. The empty alias difference of a few nanoseconds can fall within timing noise. Registering a locator took 24.22% less CPU time than pinned PHP without preload and 23.38% less with preload. Repeated registration reuses a container and the same service map.

The [cached controller benchmark](tools/benchmark-cached-controller.py) measured 18 MVC requests with Doctrine, Twig and SQLite for 21 rounds of 41 batches. The complete extension reduced median wall time from 1.561 ms to 1.426 ms without preload and from 1.593 ms to 1.450 ms with preload. The controller benchmark measures the whole extension. Its warm requests do not isolate compilation.

## Service definition method calls

[Definition](../src/Symfony/Component/DependencyInjection/Definition.php) delegates method list normalization, lookup and removal to [Rust](src/dependency_injection/calls.rs). The compiler still traverses live definitions in PHP. The [recursive pass](../src/Symfony/Component/DependencyInjection/Compiler/AbstractRecursivePass.php) and the [invalid reference pass](../src/Symfony/Component/DependencyInjection/Compiler/ResolveInvalidReferencesPass.php) both replace method lists during compilation.

- `setMethodCalls()` clears the previous calls first. Argument destructors can add calls during that assignment. If this happens, PHP appends the requested calls after them. The [bridge](src/zend_bridge.c) also keeps overridden adders and instrumented calls in PHP.
- The [adapter](src/dependency_injection.rs) reuses a packed list through Zend copy-on-write only when its tuples, cursor and next append position already match fresh PHP arrays. Otherwise it rebuilds the affected rows or returns control to PHP for coercion, references and malformed input. An invalid method name still raises the PHP exception after installing earlier valid calls. Only a true clone flag produces a third field.
- `hasMethodCall()` stops at the first exact byte match. `removeMethodCall()` removes all occurrences without renumbering the survivors. On the first match Zend duplicates the list. The original remains live until the scan finishes. If a later tuple requires PHP access the partial copy is discarded. Zend retains ownership of the arguments and objects throughout. The PHP lookup fallback adds a private helper frame when an unusual tuple executes user code.

### Method call checks

[Seven additional tests](tests/DefinitionCallsTest.php) cover inherited behavior, overridden adders, reference boundaries, index history, partial failures, custom offset access and destructors. The [integration probe](tools/test-event-dispatcher-integrations.py) calls each native entry point directly. In an isolated incorrect build, matching a suffix also removed `foobar` when asked for `bar`. Both the original `DefinitionTest::testMethodCalls` and an additional binary name case failed with and without preload.

Local comparisons matched 605 observations in each combination of JIT and preload with both backends. PHP-FPM workers agreed on 7,260 observations per configuration across twelve requests. The DI suite recorded 2,247 cases, 4,974 assertions and ten optional skips on PHP 8.5.6 and PHP 8.5.14 debug. The release runs also matched on 783 Config, 2,806 HttpKernel and 178 lifecycle cases, including relocated containers.

### Method call measurements

Run the [method call benchmark](benchmarks/container-calls.php) with the prepared test runtime and release extension.

```sh
python3 rust/tools/benchmark-json-controller.py --container-calls --iterations 12400 --rounds 11 --report-only
```

Median nanoseconds per operation on macOS arm64 with PHP 8.5.6 and OPcache compared with `42c5c3beed`. Each round uses 12,400 iterations, or 1,550 for the 128-call list. Each removal includes cloning the definition to give both implementations the same starting list.

| Operation | PHP | Extension |
| --- | ---: | ---: |
| Set one call | 127.87 | 59.73 |
| Set 16 calls with alternating clone flags | 1487.38 | 509.91 |
| Set 128 normalized calls | 10640.30 | 550.54 |
| Find the first of 128 calls | 37.69 | 34.17 |
| Look for a missing name in 128 calls | 1561.64 | 466.32 |
| Remove a missing name from a single call | 155.54 | 155.08 |
| Remove duplicate names from 16 calls | 509.83 | 336.73 |
| Remove the last entry after two deletions | 453.30 | 307.46 |

All 57 medians were lower in this run. Differences below 1% on short removals are within measurement noise. In 21 rotating CPU rounds with and without preload all 57 also had lower medians than the previous extension (`44003b4dbc`).

A separate local CPU comparison created twelve definitions with sixteen calls each and a shared service, then ran the parameter and invalid reference passes. Every fourth call used an optional missing service. The remaining twelve calls kept their arguments, clone flags and sequential keys. Across fifteen rounds of 32 builds, the combined median fell from 526.59 to 496.69 µs without preload and from 523.81 to 494.56 µs with preload compared with the previous extension. These measurements include registration and the two passes. The rest of container compilation is outside the measurement.

The [cached controller benchmark](tools/benchmark-cached-controller.py) repeated a sequence of 18 requests 41 times per round for 21 rounds. Compared with pinned PHP the median time per sequence went from 1.558 to 1.384 ms without preload and from 1.581 to 1.454 ms with preload. The complete extension was faster in 19 and 20 rounds respectively. Doctrine ORM and Twig ran in PHP.

## Parameter escaping

[ParameterBag](../src/Symfony/Component/DependencyInjection/ParameterBag/ParameterBag.php) delegates the byte operations of `escapeValue()` and `unescapeValue()` to [Rust](src/dependency_injection/quoting.rs). Escaping doubles every percent sign. Unescaping replaces non-overlapping pairs once. A run of five becomes a run of three. Array keys stay unchanged.

Rust looks for the first change before asking Zend for a result buffer. It returns unchanged strings by reference count and writes changed bytes directly into the new string. For short strings, doubling reserves space for the largest possible suffix. For longer inputs the extension counts the remaining percent signs to allocate the exact space. A scan for pairs overlaps adjacent eight-byte windows by one byte, including across embedded nulls. Runs are consumed in one pass during replacement.

The [Zend bridge](src/zend_bridge.c) rebuilds arrays in iteration order and dereferences each entry as PHP does in a by-value loop. This preserves object identity while resetting the cursor and the next integer index. Zend owns all intermediate values. The native walk stops after 48 array levels. PHP resumes traversal for deeper input, overridden methods, instrumented array calls and unsupported entries. Each direction binds its own namespaced `str_replace()` on the first string of the request. A custom binding keeps that method in PHP.

### Escaping checks

[Five additional cases](tests/ParameterEscapingTest.php) cover binary data, odd runs, array references, sparse keys, resource identity, frozen and environment bags, subclass recursion and garbage collection. An isolated extension that left all pairs unchanged failed 18 original DI tests and four additional cases, both with and without preload.

Local comparisons matched 13,476 observations in each combination of JIT and preload, with and without the extension. The previous 16,718 scanner observations also matched after making the fallback match variable explicit. Separate checks loaded a namespaced replacement before either method, after escaping and after both methods. Persistent PHP-FPM workers agreed on 161,712 observations over twelve requests per configuration.

The unchanged DI suite recorded 2,247 cases with 4,974 assertions and ten optional skips on PHP 8.5.6 and PHP 8.5.14 debug. Release runs matched on 783 Config cases, 2,806 HttpKernel cases and 171 lifecycle cases. Generated containers moved between backends in both directions.

### Escaping measurements

Run the [escaping benchmark](benchmarks/container-escaping.php) with the release extension and prepared test runtime.

```sh
python3 rust/tools/benchmark-json-controller.py --container-escaping --iterations 6600 --rounds 11 --report-only
```

Median nanoseconds per operation on macOS arm64 with PHP 8.5.6 and OPcache compared with `42c5c3beed`. Each round uses 6,600 calls per case, or 550 for strings over 100 bytes. All 34 medians fell, by 10.19% to 96.62% in this run.

| Operation | PHP | Extension |
| --- | ---: | ---: |
| Escape an unchanged identifier | 39.92 | 32.44 |
| Unescape a single pair | 39.59 | 27.32 |
| Escape a host and port | 77.13 | 56.75 |
| Unescape a sparse pair in 4,096 bytes | 329.32 | 160.08 |
| Escape a list | 368.48 | 126.65 |
| Unescape a list | 340.47 | 102.30 |
| Escape a nested map | 505.57 | 213.59 |
| Unescape a nested map | 464.35 | 180.57 |

Across 21 rotating CPU measurements, all 34 cases also improved against both the pinned PHP reference and the previous extension (`44ea857ef2`) with and without preload. A separate run of the 22 placeholder cases still measured lower medians than pinned PHP. The smallest difference, 0.94% for a missing parameter, is close to measurement noise.

The [cached controller benchmark](tools/benchmark-cached-controller.py) repeated each sequence of 18 requests 41 times per round for 21 rounds. Median time per sequence went from 1.572 to 1.413 ms without preload and from 1.606 to 1.515 ms with preload. The extension had lower times in 18 and 19 rounds respectively. These numbers cover the entire extension with PHP Doctrine ORM, Twig and SQLite. They cannot isolate the effect of parameter escaping.

## Compiler parameter placeholders

[ParameterBag](../src/Symfony/Component/DependencyInjection/ParameterBag/ParameterBag.php) calls the [Rust scanner](src/dependency_injection/placeholders.rs) from `resolveString()`. The scanner works on bytes. It skips doubled percent signs and treats a space or any byte from horizontal tab through carriage return as a separator. An invalid candidate leaves the next opening percent sign available. For longer text the extension uses `memchr` to find the next opening delimiter.

| Input | Result with `port` set to the integer 3306 |
| --- | --- |
| `%port%` | Integer 3306 |
| `:%port%` | String `:3306` |
| `%port%%port%` | String `33063306` |
| `%%port%%` | The same escaped text until the unescape pass |

An isolated name still goes through the live getter and can produce any supported parameter type. For composite text Zend stores the literal fragments and names in a packed list. PHP resolves the names in order. Each occurrence sees earlier mutations and retains its own recursion path. No Rust borrow crosses a call into user code. The [compiler pass](../src/Symfony/Component/DependencyInjection/Compiler/ResolveParameterPlaceHoldersPass.php) still visits the definitions in PHP. It can update names, keys and argument values without caching a snapshot of the bag.

The [bridge](src/zend_bridge.c) lets PHP bind the two namespaced regex calls on their first use in a request. Overridden functions, nonstandard PCRE limits, instrumentation, unsupported locales, inputs above 65,536 bytes and lists above 128 substitutions keep the PHP regex path. A successful scan clears the previous regex error. A throwing embedded replacement restores the same internal error code as `preg_replace_callback()`. The shared private replacement method changes internal backtrace frames. Getter order, exception identity and messages remain observable in PHP.

### Placeholder checks

[Ten additional tests](tests/CompilerParametersTest.php) exercise typed values, newlines, binary keys, deferred escaping, mutating and suspended getters, PCRE state, cycles, long input and environment placeholders in a real compiler pass. The [integration probe](tools/test-event-dispatcher-integrations.py) also checks the output of the native scanner. An isolated incorrect build omitted vertical tab and form feed from the whitespace set. Both the unchanged `PhpDumperTest::testPercentSpansWithWhitespaceAreNotParameters` case and a new regression test detected it with and without preload.

Local comparisons matched 16,718 observations with and without the extension across all four combinations of JIT and preload. Separate runs bound namespaced functions before the first call, after an isolated name and after a composite string. PHP-FPM workers matched 200,616 observations per configuration over twelve requests. Captured object cycles were reclaimed after each request's checks.

The full DI suite on PHP 8.5.6 and PHP 8.5.14 debug recorded 2,247 cases, 4,974 assertions and ten unchanged optional skips. The release builds matched on 783 Config cases, 2,806 HttpKernel cases and 166 lifecycle cases. All four combinations of container generation and loading passed with and without preload.

### Placeholder measurements

Run the [parameter workload](benchmarks/container-parameters.php) after preparing the test runtime and building the release extension.

```sh
python3 rust/tools/benchmark-json-controller.py --container-parameters --iterations 6600 --rounds 11 --report-only
```

Median nanoseconds per operation on macOS arm64 with PHP 8.5.6 and OPcache, compared with `42c5c3beed`. Each round used 6,600 iterations except for the compiler case, which used 132 fresh containers. The compiler case includes registering twelve definitions and running the parameter pass. It measures only that part of compilation.

| Operation | PHP | Extension |
| --- | ---: | ---: |
| Typed integer | 315.64 | 251.15 |
| Host and port | 1290.69 | 828.93 |
| Nested URL | 2154.82 | 1511.81 |
| 4,096 bytes before a placeholder | 1144.19 | 782.99 |
| Environment placeholder | 403.50 | 321.53 |
| Nested keys and values | 3286.60 | 2428.18 |
| Missing parameter | 2811.79 | 2717.18 |
| Resolve the parameter bag | 6038.95 | 4539.58 |
| Set up and run the parameter pass | 106566.29 | 82688.13 |

All 22 measured medians fell. In a separate CPU comparison, 21 rounds rotated pinned PHP, the previous extension and this build. Against pinned PHP the reductions ranged from 4.23% to 74.40% without preload and from 5.61% to 74.54% with preload. The parameter pass used 21.97% and 21.21% less CPU time respectively.

The [storefront](tools/benchmark-cached-controller.py) with Doctrine, Twig and SQLite ran 21 rounds of 41 sequences. Median time for 18 requests went from 1.967 to 1.828 ms without preload and from 2.010 to 1.837 ms with preload. Those numbers include the full extension.

## Runtime service factories

[ServiceLocator](../src/Symfony/Component/DependencyInjection/ServiceLocator.php) keeps its PHP entry points. [Rust](src/dependency_injection/lookup/factories.rs) checks the calling method, the declaring class and both writable private array slots. Only stable method identities, class metadata and namespace resolution flags survive a call. These are local to the current executor and cleared at request boundaries. A first-class callable can disappear immediately after use, so its method address never enters the cache.

[Selection](src/dependency_injection/factory.rs) reads the current factory before looking for a circular reference. A factory can replace itself, a reference can change and a non-shared service must be built again. Rust pins the selected closure before the [Zend bridge](src/zend_bridge.c) separates a shared loading array and inserts the service ID using PHP numeric key rules. PHP invokes the closure with the actual locator and releases it while the recursion guard is still visible. A nested `finally` removes the identifier even if a callback or destructor throws.

The [Contracts trait](../src/Symfony/Contracts/Service/ServiceLocatorTrait.php) handles unsupported layouts, non-closure calls, missing entries and the first cycle. Subsequent native cycles use PHP loose string comparison to find the first matching value, preserve string keys, renumber integer keys and append the original identifier. The optimized call skips the private `doGet` frame in backtraces. Missing-service diagnostics retain their original caller depth. [Rust formatting](src/dependency_injection/lookup/factories/message.rs) waits for the namespace calls needed by each list size. PHP handles nested failures, application-container suggestions, sparse tables, overridden functions and contextual rewrites of the original exception.

[Type discovery](src/dependency_injection/lookup/factories/types.rs) reads user closure return metadata without invoking the closure. It preserves the spelling of `iterable`, nullable unions and untyped factories. Mixed tables without holes use their live buckets directly. Packed and sparse inputs use the general traversal. An unsupported callable discards the tentative result and leaves reflection to the trait, including its partial cache on failure. PHP owns the final map.

### Runtime factory checks

The [ten runtime locator tests](tests/RuntimeServiceLocatorTest.php) exercise live references, callback identity, retry, mixed keys, lazy subclasses, fibers, cloning, destruction and diagnostics. A separate build with deliberately wrong type names and a missing final cycle entry failed one original test and five runtime locator tests in each startup mode. The [integration runner](tools/test-event-dispatcher-integrations.py) checks calls outside the expected receiver and verifies that type discovery never calls the factory.

The unchanged DependencyInjection suite gave matching case names, assertion counts and skips with and without the extension and preload on macOS arm64. PHP 8.5.6 NTS and PHP 8.5.14 debug, AddressSanitizer and ZTS each reported 2,247 cases, 4,974 assertions and ten existing skips. All 77 targeted cases passed with 430 assertions in both startup modes. Integration checks matched on 9,015 cases at ordinary startup and 9,303 with preload. The AddressSanitizer run used the system allocator with leak detection off.

Local checks compared pinned PHP, the branch without the extension, the prior extension and the new build. All 4,800 factory observations and two sets of 432 diagnostics using standard and overridden namespace functions agreed with OPcache off, on, preloaded, using tracing JIT and using JIT with preload. A separate check alternated 1,000 first-class callables, inherited methods, unrelated receivers and sparse arrays in each of three modes. In each preload mode, persistent PHP-FPM workers for pinned PHP, branch PHP and native execution matched on 57,600 observations over twelve requests and released all 24 captured cycles per worker.

An application check compiled a container with a decorated lazy service, factory, configurator, non-shared service and generated locator. Each of three builds ran under pinned PHP, the working tree without the extension and the working tree with the extension, with and without preload. All 18 combinations gave identical results over 20 resets each.

### Generated container compatibility

The [integration runner](tools/test-event-dispatcher-integrations.py) builds an [application container](integration/di-runtime.php) once per backend. The application registers two PHP compiler passes in reverse priority order. One assigns factories. The second verifies those assignments and adds configurators. PHP compiles the graph and dumps a container class.

The runner moves each cache file, removes its build directory and loads it in a fresh PHP process with each available backend. Each run performs 20 resets. The application checks that the generated and closure-based locators share the decorated service, that its lazy product starts only on access, and that non-shared samples are distinct and configured. It also checks which instances are reset and whether the catalog is recreated. The runner compares the resulting service numbers and type maps across all runs.

Run both directions, with and without preload, using the release library for the current platform.

```sh
python3 rust/tools/test-event-dispatcher-integrations.py --extension rust/target/release/libsymfony_rust.so
python3 rust/tools/test-event-dispatcher-integrations.py --extension rust/target/release/libsymfony_rust.so --preload
```

The PHP-only CI job also compiles, relocates and loads its own cache. Locally, PHP and the extension generated byte-identical files. A separate negative check removed the configurator from a temporary copy of the generated PHP. Both backends rejected it on release and debug builds, with and without preload.

### Runtime factory measurements

The [ordinary](https://github.com/taciclei/symfony/blob/661e2a8ccb3b7c5a7d15b553a0551e6d124070c6/rust/PERFORMANCE.md#container-factory) and [compiler-preloaded](https://github.com/taciclei/symfony/blob/661e2a8ccb3b7c5a7d15b553a0551e6d124070c6/rust/PERFORMANCE.md#container-factory-preload) reports use 15 alternating rounds of 11,000 calls to the [existing workload](benchmarks/container-factory.php). All 17 cases took less time than pinned PHP in both modes. To reproduce both runs after building the extension, run the following command.

```sh
python3 rust/tools/report-performance.py --refresh container-factory container-factory-preload --extension "$extension"
```

The [three-way comparison](performance/container-factory-comparison.csv) rotates all six orders three times, with 11,000 calls per case and round. It uses PHP 8.5.6 NTS on macOS arm64 with CLI OPcache and JIT off. The separate preload includes Container, EventDispatcher, ServicesResetter and ServiceLocator. The columns give median nanoseconds per operation for PHP at `42c5c3beed`, the [previous extension](https://github.com/taciclei/symfony/commit/73d378ee27857a5f27bc0c728c593d146647534f) and [this build](https://github.com/taciclei/symfony/commit/cc59a28552351e06096db90de125fffce99ac212). Validation processes shared the machine.

| Operation | PHP | Previous | Rust | PHP preloaded | Previous preloaded | Rust preloaded |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Existing object | 136.37 | 105.90 | 94.23 | 139.13 | 105.58 | 94.78 |
| Three nested calls | 402.25 | 323.68 | 267.27 | 427.64 | 323.41 | 267.86 |
| Cached types | 29.24 | 27.24 | 27.14 | 29.24 | 24.91 | 25.01 |
| First discovery of ten types | 1651.69 | 295.77 | 291.38 | 1646.87 | 295.15 | 293.71 |
| Iterating over ten services | 2111.32 | 1794.63 | 1670.90 | 2154.64 | 1797.79 | 1646.92 |
| Circular dependency | 966.02 | 798.33 | 810.05 | 984.87 | 802.41 | 811.68 |
| Missing service | 1174.26 | 887.31 | 876.20 | 1154.54 | 890.21 | 883.72 |

All 34 medians fell against PHP and 31 fell against the previous extension. The circular error path took 1.47% longer at ordinary startup and 1.16% longer with preload. A cached type read took 0.43% longer with preload. That read stays in PHP. Reusing Zend’s one-byte marker for an untyped closure and scanning dense buckets reduced the ordinary first type discovery from about 342 ns in the first prototype to 291 ns.

An isolated prototype skipped the Zend comparison for identical string pointers and used a dedicated append operation for new entries. Its [cycle timings](performance/factory-cycle-comparison.csv) beat this build in six of 18 ordinary rounds and ten of 18 preloaded rounds. The change gave no consistent improvement, so the published build keeps one comparison path.

#### Shared service lookup and application measurements

The [ordinary](https://github.com/taciclei/symfony/blob/661e2a8ccb3b7c5a7d15b553a0551e6d124070c6/rust/PERFORMANCE.md#container-service) and [preloaded](https://github.com/taciclei/symfony/blob/661e2a8ccb3b7c5a7d15b553a0551e6d124070c6/rust/PERFORMANCE.md#container-service-preload) `Container::get()` reports improved on all 40 lookups against PHP. A shared service with the default argument took 28.44 ns against 36.68 ns in PHP without preload and 36.36 ns against 36.70 ns with compiler preload. The latter difference is small.

The generated locator initially took 12.29% longer for a [file lookup](https://github.com/taciclei/symfony/blob/661e2a8ccb3b7c5a7d15b553a0551e6d124070c6/rust/PERFORMANCE.md#container-locator) and 2.05% longer for a [preloaded method](https://github.com/taciclei/symfony/blob/661e2a8ccb3b7c5a7d15b553a0551e6d124070c6/rust/PERFORMANCE.md#container-locator-preload) than PHP. A [repeat of all 30 comparisons](performance/factory-generated-repeat.csv) after the other checks finished used the same binary, harness and 15 rounds of 150,000 calls. These two cases then took 7.23% and 7.50% less time than PHP respectively. The report keeps the original samples. The sign change makes a speedup on either path uncertain.

The [cached storefront](tools/benchmark-cached-controller.py) runs 18 requests with Doctrine ORM, SQLite and Twig. Each [sample](performance/factory-storefront.csv) averages 36 sequences. Both series rotate the three backends through all six orders four times per startup mode. Cache files, response digests and persisted state matched. The first series ran alongside compilation and validation. The repeat started after compilation while integration checks were finishing. Times are median milliseconds per sequence.

| Series | Startup | PHP | Previous | Rust | Time saved vs PHP |
| --- | --- | ---: | ---: | ---: | ---: |
| Concurrent | Ordinary | 2.39076 | 2.14202 | 2.19613 | 8.14% |
| Concurrent | Preloaded | 2.52599 | 2.38526 | 2.46068 | 2.59% |
| After compilation | Ordinary | 1.47388 | 1.31505 | 1.31503 | 10.78% |
| After compilation | Preloaded | 1.46219 | 1.31988 | 1.32418 | 9.44% |

Against the previous extension, the concurrent series took 2.53% and 3.16% longer. In the repeat, ordinary startup was within 0.01% and preloaded execution took 0.33% longer. These results measure the entire application. They do not establish a storefront gain from the factory change alone.

In the separate [FrameworkBundle benchmark](https://github.com/taciclei/symfony/blob/661e2a8ccb3b7c5a7d15b553a0551e6d124070c6/rust/PERFORMANCE.md#bundle), ten warm requests took 6.93% less time in CLI and 8.34% less in PHP-FPM than in PHP without the extension. Cold requests took 3.38% longer. Startup took 0.56% longer cold, 10.69% longer in warm CLI and 7.64% longer under FPM.

## Merging behavior tags

[AddBehaviorDescribingTagsPass](../src/Symfony/Component/DependencyInjection/Compiler/AddBehaviorDescribingTagsPass.php) combines the existing parameter or its six defaults with the tags from each bundle. [ServicesBundle](../src/Symfony/Component/DependencyInjection/Kernel/ServicesBundle.php) runs it before the container resolves conditional definitions. The list controls which conditional tags can reach a decorator. When the parameter is still present, the decoration pass uses it to retain tags on the inner service.

The [Rust implementation](src/dependency_injection/tagged_services.rs) counts live integer keys in iteration order. A duplicate consumes a position even though only the first occurrence keeps its value. For example, adding `['proxy', 'custom']` to `['proxy']` puts `custom` at index 2. The next merge renumbers the surviving entries. Up to eight names can be compared as borrowed byte slices. Larger lists use Zend's string table. The [bridge](src/zend_bridge.c) writes one result and leaves a trailing duplicate out of the append offset. When PHP shares an empty array or a dense single entry it also shares the cursor and append offset left by previous deletions.

PHP retains the parameter reads and write, reference handling, string key replacement and conversions. Namespace overrides and observers keep the original PHP calls. Once the pass has resolved both built-ins, a later declaration cannot redirect them. Direct helper calls do not bind the pass.

[Nine tests](tests/BehaviorTagsTest.php) cover defaults, repeated merges, references, conversion counts, decoration and conditional tags. [Direct checks](integration/di-behavior-tags.php) cover the native result and namespace declarations under tracing JIT. Reversing duplicate detection in an isolated build failed five upstream DI tests and five new tests in both preload modes. PHP 8.5.6 and debug PHP 8.5.14 matched the reference on 1,024 generated containers and 26,569 pairs of lists with edits and cursor movements.

### Behavior tag measurements

The [benchmark](benchmarks/di-behavior-tags.php) times the whole pass after one warmup. It restores the parameter outside the timed region and verifies the resulting array with strict comparison. Each case runs 16,384 iterations divided by the number of additions, with a divisor of at least one and a minimum of 24 calls. The table gives median nanoseconds per call over 31 paired rounds against `42c5c3beed` on macOS arm64 with PHP 8.5.6 and OPcache.

| Case | PHP | Rust | PHP with preload | Rust with preload |
| --- | ---: | ---: | ---: | ---: |
| Both lists empty | 272.42 | 357.57 | 270.40 | 260.53 |
| One new tag | 338.03 | 261.16 | 269.38 | 259.02 |
| Defaults only | 243.39 | 204.23 | 244.93 | 196.48 |
| ServicesBundle | 323.10 | 262.58 | 324.50 | 262.57 |
| ServicesBundle twice | 474.81 | 433.05 | 470.40 | 430.37 |
| One sparse addition | 361.90 | 351.17 | 391.68 | 314.26 |
| Six distinct additions | 485.06 | 404.17 | 486.54 | 407.13 |
| 32 overlapping additions | 1199.03 | 911.06 | 1202.36 | 898.53 |
| 256 numeric strings | 8042.97 | 5383.38 | 8106.70 | 5352.22 |
| 1,024 binary strings | 32078.04 | 22418.46 | 31545.04 | 22147.71 |
| 1,024 distinct additions | 31666.71 | 21498.17 | 31362.83 | 21755.25 |
| One numeric string | 333.07 | 388.84 | 362.01 | 308.21 |

Without preload 38 of 40 cases improved by 0.15% to 41.28%. Two empty lists took 31.26% longer and one numeric string took 16.74% longer. With [compiler preload](preload/di-compiler.php) 40 of 40 cases improved by 3.65% to 41.88%. Compared with the preceding extension at `d46ec3bb6b` without preload, 40 of 40 cases improved by 0.05% to 41.76%.

Host load fluctuated during these runs. In a second series of 61 paired rounds the same 40 cases improved by 1.78% to 41.81% without preload. With preload, 39 improved and two empty lists took 285.39 ns against 275.11 ns for PHP (+3.74%). These small workloads remain sensitive to scheduling. Reusing empty and single-entry arrays avoids allocating a new result and preserves the append position.

A separate PHP-FPM check measured the first call of each request after three warmup requests. It compared 121 samples per case with the same compiler classes preloaded. Each request started with the six default names. The last two columns show subsequent calls on a fresh copy of those defaults. Values are median microseconds.

| Added tags | PHP first | Rust first | PHP repeated | Rust repeated |
| --- | ---: | ---: | ---: | ---: |
| Distinct × 1 | 3.42 | 5.08 | 0.31 | 0.21 |
| Same tag × 1 | 3.58 | 5.71 | 0.29 | 0.21 |
| Distinct × 6 | 3.71 | 5.25 | 0.42 | 0.33 |
| Same tag × 6 | 3.33 | 5.33 | 0.33 | 0.28 |
| Distinct × 64 | 4.92 | 6.42 | 1.60 | 1.05 |
| Same tag × 64 | 3.33 | 4.96 | 0.81 | 0.65 |
| Distinct × 1024 | 21.46 | 17.83 | 16.60 | 10.69 |
| Same tag × 1024 | 8.96 | 9.96 | 5.63 | 4.71 |

With 1,024 distinct additions Rust reduced first-call time by 3.63 µs. PHP was faster on the other seven first calls. Rust was faster on all eight repeated workloads. A separate comparison of 243 samples per case showed that adding this class to the preload script reduced the first call in all eight native workloads. The DI performance gate remains open.

```sh
python3 rust/tools/benchmark-json-controller.py --container-behavior-tags --extension "$SYMFONY_RUST_TEST_EXTENSION" --rounds 31 --iterations 16384
python3 rust/tools/benchmark-json-controller.py --container-behavior-tags --extension "$SYMFONY_RUST_TEST_EXTENSION" --rounds 31 --iterations 16384 --preload-compiler
```

## Compiling reset methods

[ResettableServicePass](../src/Symfony/Component/DependencyInjection/Compiler/ResettableServicePass.php) asks the [Rust reset planner](src/dependency_injection/tagged_reset.rs) to compile one service's `kernel.reset` declarations in order. It removes one leading `?`, makes that method optional and honors the exact `on_invalid` value `ignore`. Only `null`, `flag` and `only` are accepted as shutdown modes. The [runtime planner](#tagged-reset-methods) selects calls from the resulting tuples when the worker resets or shuts down.

PHP binds `str_starts_with` on its first call. It binds `substr` only on reaching a prefixed name. Each first use stays in the PHP loop. A namespace override keeps the affected work in PHP. A reference, a computed name, an invalid declaration or an active observer also leaves the list to PHP. Discarding an incomplete plan lets PHP report the error at the original point, after any earlier tracking writes.

The pass still creates a reference for a shared service with an empty declaration list. Non-shared services receive one `container.tracked_for_reset` tag per method through the original definition. PHP keeps the weak map, alias handling, overrides and removal of an unused resetter. Rust never retains a service instance.

[Seven tests](tests/ResettablePassTest.php) cover sparse declarations, binary names, optional calls, conversions, mutations, alias removal and weak ownership. [Direct checks](integration/di-resettable-pass.php) exercise the native result and the two namespace lookups under tracing JIT. Flipping the optional flag in a separate build broke eleven original DI tests and two new tests with and without preload.

### Reset compiler measurements

The [benchmark](benchmarks/di-resettable-pass.php) times the entire pass, including service discovery, references and writes. It removes the previous tracking tags outside the timed region. Each case uses a budget of 16,384 definitions per round, divided by the container size, with at least twelve calls. Both backends use PHP 8.5.6 on macOS arm64 with OPcache. The reference is `42c5c3beed`. The table reports median microseconds per pass over 31 paired rounds.

| Declarations | Services | PHP | Rust | PHP with preload | Rust with preload |
| --- | ---: | ---: | ---: | ---: | ---: |
| Shared | 1 | 0.92 | 0.73 | 0.90 | 0.68 |
| Tracked | 1 | 1.23 | 1.04 | 1.16 | 0.98 |
| Optional | 4 | 2.39 | 1.60 | 2.32 | 1.53 |
| Mixed lifetimes | 64 | 27.70 | 19.83 | 26.99 | 18.51 |
| Shutdown | 256 | 109.95 | 77.15 | 106.95 | 75.35 |
| Shared | 1024 | 552.44 | 321.20 | 467.58 | 290.92 |
| Five methods | 1024 | 1214.05 | 659.45 | 1056.11 | 564.21 |
| Five with options | 1024 | 1495.88 | 920.85 | 1205.80 | 788.36 |
| Tracked | 1024 | 508.41 | 313.73 | 408.07 | 272.55 |
| One in eight | 1024 | 92.88 | 39.09 | 90.15 | 38.21 |

For the 40 workloads, the reduction in median elapsed time was 14.89% to 57.91% without compiler preload and 15.85% to 57.67% with it. These measurements include the existing native tag lookup. In a separate 31-round comparison against the [preceding extension](https://github.com/taciclei/symfony/commit/c623950f30d9c6c463f400375526cfa5af72ea89), 38 of 40 medians fell. The largest increase was 1.15% for `unshared 1`. A separate run of 61 pairs with 65,536 calls each measured 970 ns before and 984 ns after for that case. The single non-shared service still costs an extra list allocation before PHP appends its tracking tag.

[Compiler preload](preload/di-compiler.php) now includes the pass installed by ServicesBundle, Reference and IteratorArgument. The following first calls used separate PHP-FPM workers and 243 requests per configuration after warmup. The old and expanded scripts ran with identical code for each backend. These times include the first method binding and any classes still loaded on demand.

| First call in µs | Services | PHP before | PHP after | Rust before | Rust after |
| --- | ---: | ---: | ---: | ---: | ---: |
| One method | 1 | 25.08 | 5.42 | 28.42 | 6.42 |
| Second method optional | 1 | 25.67 | 5.92 | 33.12 | 7.04 |
| One method | 4 | 25.96 | 7.38 | 32.83 | 8.50 |
| Second method optional | 4 | 30.12 | 8.38 | 37.25 | 9.83 |
| One method | 64 | 53.92 | 30.38 | 52.42 | 23.62 |
| Second method optional | 64 | 61.83 | 37.38 | 61.00 | 27.58 |
| One method | 1024 | 435.33 | 400.75 | 302.92 | 265.79 |
| Second method optional | 1024 | 549.75 | 514.79 | 358.88 | 321.88 |

The expanded script reduced the first call in both backends. The extension still took longer on one and four services. It took less time on 64 and 1,024. Host load varied during measurement. These results cover compilation only.

```sh
python3 rust/tools/benchmark-json-controller.py --container-resettable-pass --extension "$SYMFONY_RUST_TEST_EXTENSION" --rounds 31 --iterations 16384
python3 rust/tools/benchmark-json-controller.py --container-resettable-pass --extension "$SYMFONY_RUST_TEST_EXTENSION" --rounds 31 --iterations 16384 --preload-compiler
```

## Tagged reset methods

[ServicesResetter](../src/Symfony/Component/DependencyInjection/ServicesResetter.php) visits the shared service iterator and then the weak map of tracked instances. It asks the extension for the calls for one instance immediately before visiting it. An earlier callback can therefore initialize the next service, suspend a fiber or release the last strong reference to a tracked instance. The extension stores no services between visits.

[The Rust planner](src/dependency_injection/tagged_reset.rs) reads the triples emitted by [ResettableServicePass](../src/Symfony/Component/DependencyInjection/Compiler/ResettableServicePass.php) and ordinary short method names. It validates the full list before allocating an output array. Compatible lists are reused. Otherwise the [adapter](src/dependency_injection.rs) copies selected names and shutdown tuples into a Zend array in declaration order.

| Compiled shutdown mode | Between requests | At shutdown |
| --- | --- | --- |
| `null` | Call without arguments | Call without arguments |
| `flag` | Call without arguments | Pass `true` |
| `only` | Skip | Call without arguments |

The [Zend bridge](src/zend_bridge.c) returns an empty list for an uninitialized native lazy object. Custom proxies return `null` so PHP can run their initialization checks. A `false` result means the object is ready and the original PHP loop must inspect the methods as it goes. This includes optional lookups, legacy keyed maps, sparse lists and references. Resolving a referenced shutdown mode before an earlier callback runs could miss a change to that mode.

PHP invokes all callbacks in their original scope, keeps the first exception while continuing with later calls and clears both sources on shutdown even after a failure. The [reset compiler](#compiling-reset-methods) prepares the declarations before the container runs.

### Tagged reset checks

[Seven additional cases](tests/TaggedResetTest.php) cover both sources, custom proxies, weak ownership, exceptions, lazy initialization, legacy metadata, magic methods and mutation during fiber suspension. The [integration probe](tools/test-event-dispatcher-integrations.py) also verifies that planning leaves the service untouched. Suppressing the shutdown argument in an isolated Rust build failed six original tests and four additional tests in each preload mode.

The unchanged DI suite ran on PHP 8.5.6 and a PHP 8.5.14 debug build, in both backends with and without preload. Each run recorded 2,247 tests, 4,974 assertions and ten unchanged optional skips. The release runs matched on 2,806 HttpKernel cases and 146 lifecycle cases. A local comparison matched 3,000 tagged reset scenarios across PHP, the extension and pinned Symfony with and without preload and tracing JIT. Each PHP-FPM configuration matched on 36,000 observations across twelve requests per backend, including 24 cycle collection checks.

### Tagged reset measurements

Run the [reset method workload](benchmarks/container-tagged-reset.php) after preparing the test runtime and building the release extension.

```sh
python3 rust/tools/benchmark-json-controller.py --container-tagged-reset --iterations 7800 --rounds 11 --report-only
```

The table shows local median nanoseconds per reset on macOS arm64 with PHP 8.5.6 and OPcache against `42c5c3beed`. Both backends clone the resetter before shutdown since shutdown discards its service sources. The batch visits sixteen identifiers pointing to the same service. The repeated case invokes sixteen methods on a single visit.

| Scenario | PHP | Extension |
| --- | ---: | ---: |
| Plain compiled method | 322.02 | 263.22 |
| Shutdown flag | 398.34 | 320.44 |
| Deferred method between requests | 273.49 | 198.21 |
| Tracked service | 364.73 | 291.86 |
| Legacy metadata at shutdown | 635.94 | 616.56 |
| Mixed list at shutdown | 870.68 | 838.86 |
| Repeated methods at shutdown | 1618.80 | 1333.92 |
| Batch between requests | 5528.37 | 4117.43 |

All 24 cases had lower median times. A separate CPU comparison rotated the pinned version, the previous extension and this version over 21 rounds of 6,400 iterations per case. Median CPU time fell by 4.18% to 25.29% without preload and 4.07% to 25.89% with preload against the pinned version. These workloads measure dispatch using short callbacks. Costs in applications depend on the work inside each method.

A separate [cached storefront comparison](tools/benchmark-cached-controller.py) used 21 rounds of 41 sequences with Doctrine, SQLite and Twig. The complete extension reduced the median for 18 requests from 1.664 to 1.518 ms without preload and from 1.636 to 1.455 ms with preload. It finished faster in 14 and 20 of 21 rounds respectively. The application measurement includes all earlier components.

### Calls without a list

Most services have one method to call between two requests, or none. For the services of the iterator, [symfony_rust_reset_call()](src/dependency_injection/reset_call.rs) returns its name as a string, or false. `ServicesResetter` then calls the method from its own loop, without an array and without another PHP frame. A service with several calls still gets a list. The tracked instances of the weak map keep the function above.

This function also decides the optional methods, which used to send the whole list to PHP. A class cannot gain a method, so it looks in the method table of the object. An object with its own handler, such as a closure, keeps `method_exists()`. Custom proxies, references, sparse lists and older metadata return null, and the original code reads them. The function never calls PHP and keeps nothing between two services: each answer is read after the previous call.

A stack trace taken inside a reset method no longer contains the private `resetInstance()` frame. When `zend.exception_ignore_args` is off, the first exception therefore no longer retains the failing service through the arguments of that frame.

The [added tests](tests/ServiceResetCallsTest.php) run on both backends. A local comparison of 120,000 random resetters with the original class found no difference with or without the extension. They mix nested resets, exceptions, changing references, lazy objects, proxies, weak maps and destructors.

The first line below is the resetter of a small FrameworkBundle application between two requests: 16 services and 14 calls. Reading its iterator takes 1.1 µs, and the methods themselves about 1.7 µs. The other lines count the instructions for 16 services of one class. "Before" is the extension without this change.

| Resetter | PHP | Before | Now |
| --- | ---: | ---: | ---: |
| Application, in µs | 5.17 | 4.49 | 3.27 |
| Application, instructions | 67,958 | 58,322 | 44,811 |
| One method | 49,608 | 40,508 | 26,626 |
| One optional method | 54,408 | 46,121 | 29,768 |
| Missing optional method | 49,894 | 41,060 | 21,662 |
| Two methods | 64,831 | 52,756 | 54,527 |
| Shutdown method only | 41,528 | 29,287 | 19,142 |
| Metadata of an older 8.2-dev container | 72,850 | 63,874 | 71,654 |

Two methods cost 3% more than before, and the older metadata 12% more. Both stay below PHP.

### Reset without the iterator

`ServicesResetter` runs only in a server that keeps the kernel between two requests, such as a FrankenPHP worker, or in a long command. PHP-FPM builds a new kernel for each request and never resets it, so nothing here changes its times.

The iterator of the resetter is a generator with one condition per resettable service, 57 in the Symfony demo. [PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php) now also writes where these conditions look: `[true, 'cache.app', 'cache.app']` stands for a public service, its id, and its key in the list of methods. It compares the generated text of each entry, and writes nothing if one of them does more than read a shared service. The generator stays in the file. PHP uses it without the extension, at shutdown, and for a resetter that the application creates itself. A container compiled before this change works as before.

[symfony_rust_reset_services()](src/dependency_injection/reset_services.rs) reads the two maps of the container and calls the methods. It reads the maps and the methods again for each service, since a reset can create or remove another one, or shut the container down. The variable that holds the current service belongs to the PHP caller, so a removed service is destroyed at the same moment as in the original loop. The first exception goes to another variable of the caller, which throws it at the end. A later exception lives until the next one of the same service, or until the end of this service, as in PHP. The order of the visits is in [reset_loop.rs](src/dependency_injection/reset_loop.rs), which knows nothing about PHP.

Before it calls any method of a service, the function resolves all of them. It stops and gives the service to PHP if one is private, protected, missing or marked with `#[NoDiscard]`, needs an argument, or belongs to an object with its own handlers: PHP owns these messages. PHP then resets this service and continues after it. No method is called twice. Internal and deprecated methods, `__call()`, static methods and the proxies written in PHP (`LazyObjectInterface`, `LazyLoadingInterface`) stay in the native loop.

A stack trace taken in a reset method now shows a call from an internal function. When `zend.exception_ignore_args` is off, an exception can also keep a service alive for longer through the arguments of the trace, as before this change.

The [added tests](tests/ServiceResetSourcesTest.php) run on both backends. A comparison of 340,000 random resetters with the original class found no difference with the production setting of `zend.exception_ignore_args`, and none without the extension. They mix nested resets and shutdowns, subclasses, exceptions, proxies, lazy objects, weak maps and destructors that throw.

The table counts instructions. The first lines are the first reset after a page. They include the bodies of the methods, mostly those of Doctrine and Monolog, which this change does not touch. The other lines reset 26 services out of 57 with empty methods. "Before" is the extension without this change.

| Resetter | PHP | Before | Now | Now, without the extension |
| --- | ---: | ---: | ---: | ---: |
| Symfony demo, not found | 124,000 | 86,600 | 62,000 | 122,400 to 128,800 |
| Symfony demo, list of posts | 134,400 | 94,700 | 69,100 | 132,700 to 139,200 |
| Symfony demo, edit form | 149,500 | 104,100 | 75,100 | 147,500 |
| API Platform demo, not found | 149,900 | 99,900 | 65,800 | 147,500 |
| API Platform demo, one book | 165,100 | 110,900 | 74,400 | 162,300 |
| One call | 87,300 | 51,100 | 26,100 | 85,200 |
| Only at shutdown | 73,900 | 38,600 | 15,700 | 71,800 |
| Two calls | 112,500 | 96,100 | 38,000 | 110,400 |
| Nine calls | 277,200 | 239,100 | 150,700 | 275,100 |
| `__call()` | 91,400 | 55,200 | 47,100 | 89,300 |
| Proxy written in PHP | 94,500 | 108,600 | 54,800 | 92,200 |
| Internal method | 89,200 | 54,000 | 27,000 | 87,100 |
| Deprecated method | 148,300 | 112,100 | 87,600 | 146,200 |
| Private method with `__call()` | 93,200 | 57,000 | 65,400 | 91,100 |
| `#[NoDiscard]` method | 196,000 | 159,800 | 168,400 | 193,900 |

The last two lines go back to PHP for each of the 26 services: about 330 instructions more per service than before. The others save about 950 each.

### Lookups without the extension

Without the extension, the generated locators call their factory directly: 1,609 instructions, against 1,903 before and 1,608 in Symfony. A value that the locator holds itself costs 956, against 996 before and 699 in Symfony. `ServiceLocator::get()` costs 1,841, against 1,803 in Symfony. With the extension, both keep the native reads.

`Container::get()` reads the services directly, like Symfony: 530 instructions for an existing service, against 977 before and 531 in Symfony. With the extension it takes 404. A missing service still costs 3,188 without the extension, against 4,566 before and 2,545 in Symfony.

## Generated service locators

[Argument\\ServiceLocator](../src/Symfony/Component/DependencyInjection/Argument/ServiceLocator.php) receives compact arrays from [PhpDumper](../src/Symfony/Component/DependencyInjection/Dumper/PhpDumper.php). Its public methods stay in PHP. OPcache can compile the parent's iterator with a user-function call to `get()`. Replacing that override with an internal method returned the keys during iteration in an early prototype. The PHP entry point also retains the caller's scalar type checks and named arguments.

[Rust](src/dependency_injection/locator.rs) distinguishes an inline value, an argument list and a lookup requiring the original PHP scope. A single entry can hold null, an object or a reference. The [Rust reader](src/dependency_injection/lookup/arguments.rs) checks private declarations in the parent scope and verifies the actual receiver's property slots, including when a subclass shadows them. It reuses class and method metadata within the current request. First-class callables never enter this cache. The live map, closure and services are read again on each call. Only the original final `Container::getService` method qualifies. Rust selects the container itself before a declared error, checks the current public or private value and distinguishes an absent optional service from a factory call. Custom factories still run when they receive the same four arguments.

Zend owns the map and copies call arguments before PHP can suspend or replace the locator. Named, sparse and by-reference calls use PHP unpacking. The scoped method delegates missing services to the parent, preserving contextual exceptions. It can add a private frame to a trace. A lazy locator can finish initializing while PHP checks a key under tracing JIT. An empty read gets one retry when the parent knows the identifier. Explicit service types and warm reads stay in PHP. The first inferred map resolves `array_map` at the original call site. Subsequent maps use Zend keys directly when the built-in was selected. The [standalone locator](#runtime-service-factories) shares the Rust map builder and keeps its per-instance cache in PHP.

The [callback checks](src/dependency_injection/lookup/callback.rs) are shared with [Container::get()](src/dependency_injection/lookup/direct/factory.rs). For ordinary user closures, Rust checks the send mode of each supplied argument, copies two to four positional slots to the stack and asks Zend to invoke the closure. No Rust borrow of a service map crosses the call. The [Zend bridge](src/zend_bridge.c) registers the entry points. Rust checks the private reader in its declaring scope before asking Zend to call it on the actual receiver.

### Building locator maps in Rust

A [generated lookup](src/dependency_injection/lookup/arguments.rs) for an unshared method or file can invoke its callback immediately after checking the argument layout. Neither registry can supply that value. Shared rows still read the live registry. The [type map builder](src/dependency_injection/locator_map.rs) preserves the exact keys used by `array_map`. The first call from `getProvidedServices()` lets PHP resolve the function in its namespace. A call from unrelated code cannot enable this optimization.

[ContainerBuilder](src/dependency_injection/runtime_locators.rs) uses different key rules. It applies PHP’s numeric string conversion once per assignment and uses the result for both maps. A collision replaces the old value at the same index. Each entry owns a packed pair containing the deferred argument and null. Copying the argument by value detaches an outer reference and keeps any nested references. Zend owns the arrays and their contents, including partially built maps that Rust drops before returning control to PHP.

The [reference reader](src/dependency_injection/lookup/reference.rs) serves the builder, [expression factories](src/dependency_injection/expression_arguments.rs) and [dumper](src/dependency_injection/locator_dump.rs). It checks the exact class and the private declarations of the identifier, invalid-reference behavior and optional type. Only class metadata and slot offsets survive the read. Every use reads the current values. Lazy objects, subclasses and incomplete references take the PHP path before any user getter runs. [Executor state](src/dependency_injection/lookup.rs) is cleared between requests on both NTS and ZTS.

#### Compatibility checks for locator maps

On macOS arm64, PHP 8.5.6 with and without the extension and the preceding build agreed on 2,247 DI tests and 4,974 assertions, with the same ten optional skips. The 97 focused tests passed all 488 assertions. PHP 8.5.14 debug, ZTS and AddressSanitizer builds repeated the PHP and extension comparisons. Both startup modes passed. The sanitizer used the system allocator with leak detection disabled. Local checks also covered 512 maps per configuration with binary keys, integer limits, changes through references and lazy objects. Changing the unknown marker and dropping typed names in an isolated build failed three upstream tests and nine of the 46 targeted cases in both modes.

The fork matched the pinned PHP results on 640 generated locator observations and 5,664 factory observations with OPcache off, on, preloaded and under tracing JIT with and without preload. The reference for the lazy ghost was PHP without JIT. Enabling tracing JIT on the pinned source alone raised an array callback error in place of the value 7. Persistent FPM workers matched on 7,488 generated locator observations and 57,600 runtime factory observations per worker. Integration comparisons matched on 9,015 cases without preload and 9,303 with preload. The cached controller, installation and rollback checks passed in both modes with Doctrine and Twig in PHP.

#### Locator map performance

The [paired report](https://github.com/taciclei/symfony/blob/b68843be669a8e7bfa01f3befb8715147c6794f7/rust/PERFORMANCE.md#container-runtime-locators) uses 15 rounds. All 180 new comparisons took less time than PHP. The table gives median time saved across the cases in each suite. A case measures one operation in the existing benchmark, including work outside the map builder.

| Workload | Cases per mode | Ordinary | Compiler preload |
| --- | ---: | ---: | ---: |
| [Runtime construction](https://github.com/taciclei/symfony/blob/b68843be669a8e7bfa01f3befb8715147c6794f7/rust/PERFORMANCE.md#container-runtime-locators) | 24 | 36.30% | 38.58% |
| [Expression factories](https://github.com/taciclei/symfony/blob/b68843be669a8e7bfa01f3befb8715147c6794f7/rust/PERFORMANCE.md#container-expression-factories) | 24 | 8.85% | 8.71% |
| [Maps and complete dumps](https://github.com/taciclei/symfony/blob/b68843be669a8e7bfa01f3befb8715147c6794f7/rust/PERFORMANCE.md#container-locator-dumps) | 42 | 80.25% | 80.20% |

A separate [three-way comparison](performance/locator-maps-comparison.csv) rotated all six orders three times on PHP 8.5.6 NTS with CLI OPcache enabled and JIT off. It used [pinned PHP](baseline.json), the [preceding extension](https://github.com/taciclei/symfony/commit/661e2a8ccb3b7c5a7d15b553a0551e6d124070c6) and the [Rust changes](https://github.com/taciclei/symfony/commit/e9422ca3f860c15d9b34bb2d759ac81f8567ffee). Other validation processes shared the machine. The counts below compare median times for each case. Preloaded runs use the [compiler preload](preload/di-compiler.php).

| Workload | Faster than PHP | Faster than previous | Faster than PHP, preloaded | Faster than previous, preloaded |
| --- | ---: | ---: | ---: | ---: |
| Generated lookups | 14/15 | 5/15 | 14/15 | 7/15 |
| Runtime construction | 24/24 | 20/24 | 23/24 | 19/24 |
| Expression factories | 24/24 | 11/24 | 24/24 | 7/24 |
| Maps and complete dumps | 42/42 | 33/42 | 42/42 | 28/42 |
| Runtime factories | 17/17 | 8/17 | 17/17 | 7/17 |

| Operation, median ns | PHP | Previous | Rust | PHP preloaded | Previous preloaded | Rust preloaded |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Generated method | 137.71 | 126.99 | 121.87 | 164.47 | 152.00 | 141.82 |
| Generated file | 136.45 | 126.39 | 121.94 | 163.04 | 149.81 | 143.28 |
| Build 256 typed entries | 20,353.52 | 9,463.87 | 8,596.35 | 22,261.72 | 10,343.75 | 8,914.06 |
| Read a cached generated type map | 27.04 | 27.08 | 27.05 | 30.89 | 30.84 | 31.12 |
| Describe new runtime factory types | 1,857.35 | 332.22 | 352.14 | 2,143.18 | 399.92 | 430.02 |

Building 256 typed entries saved 57.76% and 59.96% against PHP and 9.17% and 13.82% against the previous extension. Some small maps and new runtime factory type maps took longer than the previous build. The three losses against PHP were cached reads that stay in PHP in both modes and a one-entry sparse map with preload (410.37 versus 409.90 ns).

The paired report has two slower DI cases. The [custom callback](https://github.com/taciclei/symfony/blob/b68843be669a8e7bfa01f3befb8715147c6794f7/rust/PERFORMANCE.md#container-locator) took 8.08% longer despite winning nine of 15 pairs. A [repeat of eight suites](performance/locator-maps-repeat.csv) measured a gain of 18.30% there, 5.25% on the preloaded sparse map and a loss of 0.30% on the ordinary cached read. The [preloaded shared lookup](https://github.com/taciclei/symfony/blob/b68843be669a8e7bfa01f3befb8715147c6794f7/rust/PERFORMANCE.md#container-service-preload) with the default argument took 0.56% longer, then 2.16% longer on repeat (35.71 versus 34.96 ns). The same lookup without preload saved 23.18% and 22.83%. The performance gate remains open.

The [application](https://github.com/taciclei/symfony/blob/b68843be669a8e7bfa01f3befb8715147c6794f7/rust/PERFORMANCE.md#bundle) saved 7.83% on ten warm CLI requests and 6.92% on ten FPM requests. All three startup measurements and ten cold requests took longer with the extension. The [JSON controller](https://github.com/taciclei/symfony/blob/b68843be669a8e7bfa01f3befb8715147c6794f7/rust/PERFORMANCE.md#json-controller) saved 29.04% to 34.99% across four cases. These application timings include the entire extension.

### Locator checks

#### Native locator validation

[The Rust reader](https://github.com/taciclei/symfony/commit/9d11eaf8bd0ed7660b3587a158a8ab944cf95c00) matched the current PHP fallback and the preceding extension on PHP 8.5.6 with and without preload. Each of the six runs had the same 2,247 DI cases, 4,974 assertions and ten optional skips. The same per-test results matched in twelve runs on PHP 8.5.14 across debug, ASan and ZTS builds, with and without the extension and preload. All 50 additional cases and 314 assertions passed on each build. The ASan runs disabled the Zend allocator and leak detection. Returning null for a shared service in an isolated build failed both [PhpDumperTest::testServiceLocatorArgument](../src/Symfony/Component/DependencyInjection/Tests/Dumper/PhpDumperTest.php) and [ArgumentLocatorTest::testGeneratedLookupsReadTheCurrentRegistry](tests/ArgumentLocatorTest.php) in both modes.

A local probe compared 625 locator results and 15 namespace and typing results with the pinned PHP implementation. The fork matched that reference with OPcache off, enabled, preloaded, with tracing JIT and with tracing JIT plus preload. The reference here is stock PHP without JIT. With tracing JIT, stock Symfony raised an array callback error for a lazy ghost in place of the expected integer 7. The fork returned 7 across all modes. Each FPM worker matched the pinned results on 7,488 cases across twelve requests and released all 24 cycles in each startup mode.

Explicitly preloading the locator itself also passed. OPcache reported the expected source file and class before autoloading. All six locator cases passed with tracing JIT on and off and another 7,488 FPM cases matched. A separate 1,024-iteration check replaced the map and callback during nested calls, alternated parent and child private slots, passed a fourth argument by reference and verified that the objects could be collected.

The integration comparisons matched on 9,015 cases without preload and 9,303 with preload. The [cached controller](tools/test-cached-controller.py), [Composer installation and rollback](tools/test-native-install.py) and [FrameworkBundle application](tools/test-bundle-install.py) passed in both modes. The isolated build returning null also demonstrated a coverage difference. The cached controller still passed. FrameworkBundle failed in both modes at [Container::getEnv()](../src/Symfony/Component/DependencyInjection/Container.php#L484) when the locator returned null for an environment variable processor.

The shared callback code also matched the previous extension on 6,393 lines of strict and weak `get()` argument probes per mode. Separate checks against pinned PHP covered 4,800 scenarios, 85,248 lookups of changing keys and 61,440 calls per persistent worker in each startup mode.

#### Earlier locator checks

[Six additional tests](tests/ArgumentLocatorTest.php) exercise generated tuples, custom factories, iteration with shadow properties, live references, suspension, lazy initialization and key order. Returning null for the container itself in an isolated Rust build failed the new identity check in both modes while the original suite passed. The existing dumper tests exercise public, private, non-shared, failed and synthetic services.

The original DI suite matched on PHP 8.5.6 and a PHP 8.5.14 debug build with and without preload. Each run recorded 2,247 tests, 4,974 assertions and ten unchanged optional skips. Both backends matched on 2,806 HttpKernel cases and 139 lifecycle cases. A local comparison of 625 locator results agreed with the pinned non-JIT PHP reference across eight combinations of backend, preload and tracing JIT. The reference itself differed on a lazy ghost under JIT. Each PHP-FPM configuration matched on 7,488 locator observations across twelve requests per backend with 24 cycle collection checks.

### Locator measurements

#### Native locator measurements

The [three-way comparison](performance/container-locator-comparison.csv) uses the [unchanged workload](benchmarks/container-locator.php) on PHP 8.5.6 NTS, macOS arm64, CLI OPcache and JIT off. Every order of the three backends ran three times, for 18 rounds of 150,000 operations per locator and service case, and 10,000 per construction and recovery case. The preloaded run loads Container and EventDispatcher. The PHP source is `42c5c3beed`, the [previous extension](https://github.com/taciclei/symfony/commit/01b6715c3202cf80ab25464f950c1a1461e7be61) is `01b6715c32` and the native reader is `9d11eaf8bd`. Validation processes shared the machine. Values are medians in nanoseconds per call.

| Startup | Case | PHP | Previous extension | Native reader | Time saved vs PHP |
| --- | --- | ---: | ---: | ---: | ---: |
| Ordinary | Inline object | 58.667 | 32.725 | 31.151 | 46.90% |
| Ordinary | Public service | 106.731 | 46.065 | 45.779 | 57.11% |
| Ordinary | Private service | 106.344 | 45.771 | 44.899 | 57.78% |
| Ordinary | Non-shared method | 139.227 | 131.325 | 128.322 | 7.83% |
| Ordinary | Custom factory | 70.795 | 59.154 | 56.948 | 19.56% |
| Preloaded | Public service | 106.547 | 45.676 | 45.761 | 57.05% |
| Preloaded | Cached types | 27.220 | 27.327 | 27.432 | -0.78% |

All 26 lookups and both type inference cases were faster than PHP. Both cached type reads stayed in PHP and showed no gain. Compared with the preceding extension, 26 of 30 medians fell. Public service retrieval with preload took 0.19% longer, cached types with preload took 0.38% longer and constructing the type map took 0.15% and 0.28% longer. The [paired report](https://github.com/taciclei/symfony/blob/73d378ee27857a5f27bc0c728c593d146647534f/rust/PERFORMANCE.md#container-locator) runs 15 alternating rounds, with a separate [compiler preload](https://github.com/taciclei/symfony/blob/73d378ee27857a5f27bc0c728c593d146647534f/rust/PERFORMANCE.md#container-locator-preload) that includes the standard passes.

For the shared callback code, the same three-way comparison found lower times than PHP on 39 of 40 direct service lookups and all 20 construction and recovery cases. Against the previous extension, 15 of 40 direct lookup medians and nine of 20 construction and recovery medians fell. The largest increase was 4.05% on a direct shared service with an explicit behavior argument. With compiler preload, the [paired service report](https://github.com/taciclei/symfony/blob/73d378ee27857a5f27bc0c728c593d146647534f/rust/PERFORMANCE.md#container-service-preload) measured 36.556 ns for a shared service with the default argument against 36.230 ns in PHP.

The [application measurements](https://github.com/taciclei/symfony/blob/73d378ee27857a5f27bc0c728c593d146647534f/rust/PERFORMANCE.md#bundle) cover the complete extension. Ten requests were 5.30% faster in a running FPM worker and 6.36% faster in warm CLI. The cold batch, warm CLI boot and FPM boot took 3.36%, 8.04% and 7.67% longer respectively.

#### Storefront with generated locators

The [cached storefront](tools/benchmark-cached-controller.py) compared PHP at `42c5c3beed`, the extension at `9d11eaf8bd` and an isolated prototype. Each of the six orders ran four times on PHP 8.5.6 NTS, macOS arm64, CLI OPcache. Each [sample](performance/locator-storefront.csv) averages 36 sequences of 18 requests. The [application preload](mvc-runtime/preload.php) loads the container builder, event dispatcher, kernel and routing classes. All three builds produced matching cache, response and persisted state digests. Times below are medians in milliseconds for the full sequence.

| Startup | PHP | Extension | Prototype | Extension time saved vs PHP |
| --- | ---: | ---: | ---: | ---: |
| Ordinary | 1.59840 | 1.46049 | 1.46044 | 8.63% |
| Preloaded | 1.58870 | 1.45357 | 1.46183 | 8.51% |

The prototype returned a shared service before reading the alias and factory slots, then looked up only the alias target on a miss. Over 18 rounds rotating the three backends it saved 6.59% on a direct `get()` with the default argument. Only five of twenty ordinary retrieval cases improved. It won 12 of 24 storefront pairs without preload and nine with preload, where it took 0.57% longer. The published extension keeps the original read order. It beat PHP in all 24 storefront pairs in each mode. These measurements cover the full request cycle.

#### Earlier locator measurements

Run the [fifteen-case workload](benchmarks/container-locator.php) with OPcache after preparing the test runtime and building the release extension.

```sh
python3 rust/tools/benchmark-json-controller.py --container-locator --iterations 73000 --rounds 11 --report-only
```

These are local median nanoseconds per operation on macOS arm64 with PHP 8.5.6 against `42c5c3beed`.

| Operation | PHP | Extension |
| --- | ---: | ---: |
| Inline object | 57.99 | 32.59 |
| Initialized public service | 104.27 | 45.68 |
| Initialized private service | 103.91 | 45.31 |
| Missing optional service | 99.50 | 42.63 |
| Non-shared method | 135.79 | 129.47 |
| Non-shared file loader | 135.67 | 128.91 |
| Custom factory | 68.99 | 57.48 |
| Cached types | 26.98 | 26.72 |
| Construct locator and infer twelve types | 511.97 | 233.59 |

A separate CPU comparison rotated the reference, the previous extension and this revision for 21 rounds with 76,500 iterations per case. The fourteen operations using native code had lower medians in both modes. Reading previously cached types stayed near 27 ns and varied in both directions. The file and method cases use lightweight callbacks. Application time also depends on what the factories do.

In a separate run of the [cached storefront](tools/benchmark-cached-controller.py), the complete extension reduced median time for 18 requests from 1.669 to 1.548 ms without preload and from 1.754 to 1.646 ms with preload. The comparison used 21 alternating rounds of 41 sequences, with Doctrine, SQLite and Twig. These results include earlier components and cannot isolate the contribution of this change.

## Service reset and shutdown

[Container::reset()](../src/Symfony/Component/DependencyInjection/Container.php) still accepts its optional shutdown signal through the existing PHP calling convention. It asks the live container for `services_resetter`. When present and truthy, this single service replaces the traversal. PHP calls it directly, even when lazy. A trial using a one-element array and a second extension call took 11% longer than pinned PHP with preload. Removing both costs kept the original call scope.

For the ordinary traversal PHP combines public and private services with array union. Public keys take priority. Different keys pointing at the same service remain separate calls. The PHP loop skips the container itself and values outside `ResetInterface`. For every remaining entry [Rust](src/dependency_injection/reset.rs) decides whether to skip the entry, call `reset()`, forward `reset(true)` or run the original proxy checks.

The [Zend bridge](src/zend_bridge.c) reads the current initialization flag on each visit. An earlier callback may initialize a later proxy or suspend a fiber and allow a referenced entry to change. The bridge caches interface and container class pointers for the current request and refreshes them when the loaded class count changes. It holds no service objects. Symfony lazy objects and ProxyManager proxies keep their user-defined initialization checks in PHP. The internal helper returns the argument count, a negative value to skip an entry or null for the scoped checks.

PHP owns callback invocation and exception identity. The first traversal failure survives subsequent failures and is rethrown only on shutdown. The existing finally block clears service maps, factories, the environment cache, the reset map and the captured closures. The separate tagged method dispatcher in `ServicesResetter` remains PHP code.

### Reset checks

The [five new cases](tests/ContainerResetTest.php) cover key collisions, repeated instances, failure order, a proxy initialized during traversal, a suspended fiber with a live reference, custom proxy hooks and dedicated resetters. A separate build that never forwarded shutdown during traversal failed three original tests and four new tests in each configuration. The [integration runner](tools/test-event-dispatcher-integrations.py) also checks the native decision for a ghost without initializing it.

The original DI suite matched on PHP 8.5.6 and a PHP 8.5.14 debug build, with and without preload. Each run had 2,247 tests, 4,974 assertions and ten unchanged optional skips. Both backends matched on 2,806 HttpKernel cases, 133 lifecycle cases and 4,226 supplemental cases. Local CLI comparisons matched the pinned interpreter on 6,720 reset cases in ordinary, preloaded and tracing JIT modes. A separate check covered a SimpleXML resetter whose boolean value is false. Each PHP-FPM configuration matched on 80,640 reset cases and 24 collection checks over 12 requests on a reused worker per backend.

### Reset measurements

Run the [reset workload](benchmarks/container-reset.php) from the repository root after building the extension and preparing the test runtime.

```sh
python3 rust/tools/benchmark-json-controller.py --container-reset --iterations 5300 --rounds 11 --report-only
```

The following median wall times in nanoseconds include restoring the maps before each reset. The local run used macOS arm64, PHP 8.5.6 and CLI OPcache. Each row shows one case without the shutdown flag and the same case with it.

| Services | PHP reset | Extension reset | PHP shutdown | Extension shutdown |
| --- | ---: | ---: | ---: | ---: |
| Empty | 302.27 | 152.41 | 324.22 | 173.55 |
| One ordinary resettable service | 453.09 | 225.11 | 485.02 | 248.01 |
| Uninitialized ghost | 429.74 | 202.78 | 452.07 | 224.55 |
| Dedicated resetter | 211.91 | 165.58 | 244.25 | 206.05 |
| 32 shutdown-aware entries | 4,591.01 | 2,190.13 | 5,336.21 | 2,911.92 |
| Overlapping public and private maps | 9,272.02 | 4,527.00 | 10,576.29 | 5,219.30 |

All 20 wall time medians fell by 15.53% to 52.81% against pinned PHP. The separate retrieval and availability workloads showed lower medians on 20 of 20 and 26 of 26 cases.

A local comparison rotated pinned PHP, the extension at `eac8e929ac` and this build for 21 rounds of 4,300 calls. Median user CPU time fell by 15.54% to 52.73% without preload and 8.40% to 51.79% with preload against pinned PHP. Fourteen cases improved against the previous extension in each configuration. The six cases with no resettable entries cost 2 to 6 ns more per call. A separate check spanning three to 48 distinct service classes improved against both baselines in all eight cases, with and without preload.

The full cached application returned matching results with Doctrine, Twig and SQLite. Across 21 rounds of 41 sequences of 18 requests, median time fell from 1.554 ms to 1.385 ms without preload and from 1.545 ms to 1.399 ms with preload. This comparison measures the complete extension.

The separate private Cargo 0.0.23 workspace reuses the Rust reset rule. It passed 161 tests and 24 offline examples. The consumer supplies each service's state and performs the selected call.

## Cycles and failed construction

When the resolved identifier is already in the loading map, the [Rust adapter](src/dependency_injection/lookup/maker.rs) distinguishes a null slot from an active guard. A null slot may be a reference. PHP performs the write in that case. Even a false value counts as an active guard.

For a cycle, PHP first loads the exception class and resolves the unqualified array helpers at their usual call sites. This preserves autoload side effects and the order in which applications define namespace functions. After a successful check of those built-ins, [Rust](src/dependency_injection/lookup/loading.rs) can fill one packed array directly on later cycles in the request. It copies all live keys in insertion order, including integer and binary keys, then appends the exact string identifier. PHP constructs the exception. Required lookups through the preloaded trait call the default maker directly in PHP after Rust selects the identifier. This avoids an extra internal frame in the exception trace.

On failure, [Rust](src/dependency_injection/recovery.rs) checks for partial entries, including keys with null values. It checks the private key only if the public key is absent. When a public entry exists, [Container::make()](../src/Symfony/Component/DependencyInjection/Container.php) unsets it before reading the private map. A destructor can replace that map, reenter the container or throw. Both unsets stay in the original PHP scope so the destructor sees the original caller. The existing finally block releases the loading guard. Hooks, references to whole maps and lazy receivers keep scoped PHP access.

The same module marks services and locator factories as loading. It replaces three C helpers and duplicates a shared loading map before the first write, as Zend does. A random comparison of 36,000 container and locator graphs matched the previous extension. It matched pinned PHP except for the order in which the garbage collector destroys cyclic objects. Construction and cycle timings stayed within about 2% of the previous build.

### Recovery checks

The [five new tests](tests/ContainerRecoveryTest.php) cover cycle paths, alias resolution, destructor order, references, snapshots and property hooks. Skipping private-only cleanup in an isolated build failed one original case and one new case with and without preload. The [integration runner](tools/test-event-dispatcher-integrations.py) checks namespace overrides installed before and after the first cycle, then forces the scoped path. The earlier prototype incorrectly picked up a late definition.

The original DI suite matched on PHP 8.5.6 and a PHP 8.5.14 debug build in both configurations with 2,247 cases, 4,974 assertions and ten unchanged optional skips. The 2,806 HttpKernel cases and 128 lifecycle cases also matched. The supplemental suite passed 4,221 cases and 46,097 assertions per backend. A local comparison against the pinned PHP interpreter covered 5,761 recovery scenarios, including first autoload, changing maps, destructor exceptions and retries. Each PHP-FPM configuration matched across 192 binding checks on one reused worker per backend, 100,800 construction cases and 61,440 other lookups.

### Original container and native entry points

Loading the extension alongside the [original Symfony container](https://github.com/symfony/symfony/blob/42c5c3beede03d0783a2d9d49161a53ca8957fcd/src/Symfony/Component/DependencyInjection/Container.php) leaves its user-defined `get()` method in place. Reflection confirmed this with and without OPcache preload. Installing the extension alone gives that method no native acceleration. In this fork a normal release build supplies an internal method. The [preloaded trait](../src/Symfony/Component/DependencyInjection/Internal/ContainerAvailability.php) calls the Rust lookup and invokes the selected factory in the public PHP frame.

An isolated checkout of the pinned source ran the same complete DI suite with the extension off and on, both with and without preload. The results matched the fork by test name, assertions and skip status across all eight runs on PHP 8.5.6. Each had 2,247 tests, 4,974 assertions and ten existing skips. Separate comparisons against the original container covered 4,800 service scenarios, 85,248 key lookups and 64 requests of 960 lookups each in a single FPM worker per configuration.

The 30 targeted tests for lookup, availability, optional services, construction and rollback passed with 215 assertions in both startup modes. They also passed on PHP 8.5.14 debug, AddressSanitizer and ZTS builds. The wider integration runner matched 9,015 cases without preload and 9,303 with preload. No PHP source or existing test changed in this slice.

Two deliberately broken extension builds verified coverage without editing a test. Returning false for a declared service method caused 74 errors and five failures in the original suite in each startup mode. Suppressing private-only cleanup failed `ContainerRecoveryTest::testPrivateNullEntryIsRemovedWithoutChangingASnapshot` both times.

### Recovery measurements

#### Rust construction and rollback handlers

The [ordinary](https://github.com/taciclei/symfony/blob/d6fabd5269e9e98bec3554be5d7a958453db958c/rust/PERFORMANCE.md#container-recovery) and [compiler-preloaded](https://github.com/taciclei/symfony/blob/d6fabd5269e9e98bec3554be5d7a958453db958c/rust/PERFORMANCE.md#container-recovery-preload) comparisons at [`5beb5b4359`](https://github.com/taciclei/symfony/commit/5beb5b43590acfebaacdcc7b3e6318caa3c69f75) each use 15 alternating rounds of 35,500 calls per case. The extension had lower medians than the pinned PHP container in all 20 comparisons. The table shows median elapsed nanoseconds for five of the ten operations.

| Operation | PHP | Extension | Time saved | PHP with preload | Extension with preload | Time saved with preload |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Successful method | 230.34 | 159.38 | 30.81% | 230.53 | 174.19 | 24.44% |
| One active key | 590.94 | 507.60 | 14.10% | 587.60 | 539.06 | 8.26% |
| Long cycle | 1,762.27 | 1,679.64 | 4.69% | 1,757.20 | 1,702.97 | 3.09% |
| Private entry only | 660.47 | 586.19 | 11.25% | 653.08 | 613.95 | 5.99% |
| Public and private entries | 675.64 | 608.62 | 9.92% | 672.27 | 638.34 | 5.05% |

A [separate three-way run](performance/container-creation-comparison.csv) rotated PHP at `42c5c3beed`, the preceding extension at `4b0b4ae87a` and this build through all six execution orders three times. Each round ran 10,000 calls per [recovery case](benchmarks/container-recovery.php) and 150,000 per [retrieval case](benchmarks/container-service.php) on macOS arm64 with PHP 8.5.6 NTS, CLI OPcache and JIT off. This run preloaded only Container and EventDispatcher. All 60 medians beat PHP. Compared with the preceding extension, 19 of 20 recovery medians fell. The short preloaded cycle took 540.80 ns against 538.34 ns, an increase of 0.46%. Only 19 of 40 retrieval medians fell against the preceding extension.

The [compiler-preloaded retrieval comparison](https://github.com/taciclei/symfony/blob/d6fabd5269e9e98bec3554be5d7a958453db958c/rust/PERFORMANCE.md#container-service-preload) still shows a small cost for a shared service with the default argument. It took 36.877 ns against 36.331 ns in PHP, with three wins in 15 pairs. The corresponding [ordinary call](https://github.com/taciclei/symfony/blob/d6fabd5269e9e98bec3554be5d7a958453db958c/rust/PERFORMANCE.md#container-service) took 28.776 ns against 36.991 ns. A prototype remembered a bucket index and verified the current key and value on every read. Over 21 compiler-preloaded rounds this case took 37.586 ns against 36.688 ns in PHP. The build without the index took 36.843 ns against 36.809 ns in its own 21 paired rounds. The extension retains no bucket index.

The [FrameworkBundle run](https://github.com/taciclei/symfony/blob/d6fabd5269e9e98bec3554be5d7a958453db958c/rust/PERFORMANCE.md#bundle) includes Doctrine and Twig in PHP. A batch of ten requests took 0.879 ms against 0.944 ms in a persistent FPM worker and 0.887 ms against 0.959 ms in warm CLI. The cold batch, warm CLI boot and FPM boot took longer than PHP. These application timings include other components and do not isolate the cost of service creation.

#### Earlier recovery measurements

The [benchmark](benchmarks/container-recovery.php) checks a successful construction, five circular lookups and four kinds of failed service. Run it from the repository root after building the extension and setting up the isolated test runtime.

```sh
python3 rust/tools/benchmark-json-controller.py --container-recovery --rounds 21 --iterations 35500 --report-only
```

On macOS arm64 with PHP 8.5.6 and CLI OPcache, median wall time in nanoseconds fell in all ten cases. These measurements cover repeated calls after warmup.

| Case | Pinned PHP | Extension |
| --- | ---: | ---: |
| Successful method | 229.59 | 161.99 |
| One active key | 586.86 | 510.76 |
| 101 active keys | 1,758.21 | 1,681.80 |
| Numeric key | 614.04 | 538.08 |
| Sparse map | 620.37 | 546.38 |
| Nested cycle | 1,583.82 | 1,348.86 |
| No partial instance | 639.24 | 565.14 |
| Public instance | 654.34 | 605.41 |
| Private instance | 654.50 | 597.08 |
| Both maps | 674.23 | 624.44 |

A separate local comparison rotated pinned PHP, the extension at `f37406b875` and this build for 24 rounds of 15,500 calls. For the nine failure cases median user CPU time fell by 4.02% to 14.25% without preload and 2.64% to 11.11% with preload against pinned PHP. Against the preceding extension all five cycles improved in both configurations. The four cleanup cases improved with preload. Without preload they took 2 to 25 ns longer per call. The first prototype copied each string separately and took about 92% longer than PHP on the preloaded long cycle. Copying keys into a single packed Zend array removed that regression.

The separate wall time benchmarks showed lower medians for all 20 service lookups and 26 availability checks over 11 rounds. The cached application with Doctrine, Twig and SQLite returned identical results in every cache phase. Across 21 rounds of 41 sequences, median elapsed time for 18 requests fell from 1.580 ms to 1.440 ms without preload and from 1.606 ms to 1.463 ms with preload. Those numbers compare the full extension to pinned PHP.

The private Cargo 0.0.22 example uses the same cleanup rule in a separate Rust consumer. Its workspace passed 156 tests and 23 offline examples. The Rust caller owns the service maps and the PHP adapter keeps Symfony objects under Zend ownership.

## Starting service construction

[Container::make()](../src/Symfony/Component/DependencyInjection/Container.php) keeps the original three arguments. After the earlier lookup and factory checks, the [Rust selector](src/dependency_injection/creation.rs) reads the live declaration maps for the resolved service identifier.

| First matching condition | Behavior |
| --- | --- |
| The loading array already has the key | Check for a cycle and preserve writes through a reference to null |
| The caller requests no initialization | Skip the file and method checks |
| The file entry is non-null | Call the existing PHP loader, even when the same key has a method |
| The method entry is a string | Call it in container scope with the original receiver |
| The method entry has an unusual type | Keep PHP conversion and error handling |
| Neither declaration exists | Leave missing-service handling to the container |

The [Rust handlers](src/dependency_injection/lookup/maker.rs) check the private static caller, its three arguments, the declaring scope and the receiver on both construction and rollback. A first-class callable can disappear after a call. Only the class identity, scope and verified property offsets enter the request cache. A different receiver class requires fresh offsets. Every call reads the current maps.

Rust copies the selected method name and ends its map borrows before the [Zend bridge](src/zend_bridge.c) separates the loading array on write and inserts the key using PHP numeric-string rules. The return value is null for scoped PHP access, an array for a cycle, true for a file, a string for a method and false for no construction.

PHP executes the callback so overrides and magic methods retain their scope. The catch block runs the selected cleanup on failure. The finally block removes the loading key even when the service changes the container during construction. Lazy objects, property hooks and references to whole maps keep their scoped access. PHP also builds exception messages and alternatives.

### Construction checks

The [six new cases](tests/ContainerCreationTest.php) include a suspended service, a nested lookup on another receiver, a file failure followed by a successful retry, a numeric key, a referenced null and a changing magic method name. Redirecting file selections to the missing-service path in a separate build broke six original cases and two new cases with and without preload.

The original DI suite matched on PHP 8.5.6 and a PHP 8.5.14 debug build in both modes, with 2,247 cases, 4,974 assertions and the same ten optional skips. The integration runner matched on 2,806 HttpKernel and 123 lifecycle cases. Both backends passed the 4,216 supplemental cases. Local CLI probes compared 8,400 construction cases, 4,800 service cases and 924 loading and callback cases against the pinned interpreter. Only the source location of a PHP argument error was normalized in the construction comparison. Each PHP-FPM configuration matched pinned PHP on 100,800 construction cases and 61,440 additional lookups.

### Construction measurements

On macOS arm64 with PHP 8.5.6 and CLI OPcache the local comparison rotated pinned Symfony, the previous extension at `ec09c31f4a` and this build. The table gives median user CPU time in nanoseconds for 24 rounds of 89,500 calls. The file case uses an overridden loader that returns a prepared object so the measurement excludes disk I/O.

| Preload | Lookup | PHP | Previous | Current | Saved vs PHP | Saved vs previous |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| Off | File | 193.2 | 164.4 | 148.4 | 23.2% | 9.7% |
| Off | Method | 237.9 | 209.3 | 171.7 | 27.8% | 18.0% |
| Off | Aliased method | 239.4 | 215.3 | 177.5 | 25.9% | 17.5% |
| Off | Method with default behavior | 236.9 | 208.3 | 168.7 | 28.8% | 19.0% |
| On | File | 193.4 | 172.0 | 156.5 | 19.1% | 9.0% |
| On | Method | 238.1 | 218.6 | 179.7 | 24.5% | 17.8% |
| On | Aliased method | 239.8 | 224.7 | 185.4 | 22.7% | 17.5% |
| On | Method with default behavior | 237.0 | 218.2 | 180.4 | 23.9% | 17.3% |

All 22 cases had lower medians than pinned PHP in each configuration. Against the previous extension, 12 of 22 had lower medians without preload and six with preload. The gains were concentrated in construction. The unchanged [lookup benchmark](benchmarks/container-service.php) showed lower wall time medians in 20 of 20 cases over 11 rounds of 286,000 calls. The availability comparison also improved in all 26 cases over 11 rounds of 150,000 calls.

The [storefront benchmark](tools/benchmark-cached-controller.py) ran 21 rounds of 41 sequences of 18 requests. Outputs matched. The median elapsed time per sequence fell from 1.550 ms to 1.365 ms without preload and from 1.551 ms to 1.416 ms with preload. Both configurations improved in 21 of 21 rounds against pinned Symfony. The benchmark compares the full extension with PHP and does not isolate the effect of this change. Earlier runs on this host showed substantial variability.

The local Cargo 0.0.21 archive exercised the same selection rule in a separate Rust consumer. Its workspace passed 152 tests and 22 examples offline. The consumer supplies the state and handles the selected source.

## Optional service lookups

After the [service selection](src/dependency_injection/selection.rs) step, Rust can [finish an optional lookup](src/dependency_injection/optional.rs) without calling PHP when the result is known to be null.

| Condition after resolving one alias | Decision |
| --- | --- |
| Shared instance, container or factory | Keep the normal selection result |
| Required service | PHP constructs the service or reports its absence |
| Ignore uninitialized references | Return null without reading the declaration maps |
| Another optional lookup | Check the file map before the method map. Return null if neither has a non-null entry |

The [Rust handler](src/dependency_injection/lookup/direct.rs) only skips a call to the original private maker with ordinary maps and an empty loading array. The first call still initializes the maker in PHP. A replacement closure, an active construction, an existing null loading entry, references to entire maps and custom property access keep the original path. Numeric array keys also keep that path. Inserting a temporary numeric key and removing it can change the next integer key assigned by PHP.

The [five additional cases](tests/ContainerOptionalServiceTest.php) cover live declarations, reentry, cleanup, numeric aliases, loading hooks and required lookups. The original 2,247 DI tests, 2,806 HttpKernel tests and 117 lifecycle cases matched with and without preload. Both PHP-FPM configurations matched pinned PHP on 61,440 service lookups each. A separate local comparison matched on 924 loading and callback cases, 4,800 service cases and 8,400 construction cases, including circular references and failures. The comparison used the interpreter as reference and normalized the source location of a PHP argument error. In a separate build, returning null when either declaration map missed caused two original tests and two new cases to fail in both configurations.

### Optional lookup measurements

On macOS arm64 with PHP 8.5.6 and CLI OPcache, the unchanged [service benchmark](benchmarks/container-service.php) ran 11 rounds of 286,000 lookups. Median wall time fell by 5.9% to 83.5% in all 20 cases against pinned PHP. The availability benchmark ran 11 rounds of 150,000 calls and showed lower medians in all 26 cases.

The table gives median user CPU time in nanoseconds across 24 rounds of 62,300 lookups. Each round rotated pinned PHP, the previous extension at `7e55d67a01` and this revision. The file case uses a separate local probe. The last two columns give the reduction against pinned PHP.

| Lookup | PHP | Previous | Current | PHP with preload | Previous with preload | Current with preload | Saved | Saved with preload |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Empty container | 185.6 | 150.2 | 32.7 | 189.7 | 158.9 | 41.2 | 82.4% | 78.3% |
| Skip file | 180.5 | 152.2 | 41.9 | 176.9 | 158.5 | 48.9 | 76.8% | 72.4% |
| Skip method | 189.2 | 169.3 | 44.0 | 192.8 | 168.2 | 50.5 | 76.8% | 73.8% |
| Missing | 194.8 | 165.0 | 47.3 | 193.4 | 170.8 | 53.9 | 75.7% | 72.1% |
| Alias to missing | 191.6 | 167.6 | 45.6 | 190.2 | 169.7 | 52.4 | 76.2% | 72.4% |
| Null slot | 187.3 | 160.3 | 43.6 | 182.7 | 167.3 | 51.2 | 76.7% | 72.0% |

Across 22 cases, 22 medians were lower than PHP without preload and 21 with preload. The shared service with the default argument took 40.3 ns against 40.0 ns with preload. A repeat over 33 rounds of 625,000 lookups per case showed lower medians in all four shared cases, including a 1.9% reduction for that case. The changes outside optional lookups were mixed against the previous extension. These measurements describe individual service calls.

A separate Cargo consumer exercised the same Rust rule without PHP. The local 0.0.20 archive includes 25 modules and passed 146 tests and 21 offline examples.

## Service retrieval

[Container::get()](../src/Symfony/Component/DependencyInjection/Internal/ContainerAvailability.php) uses a [Rust rule](src/dependency_injection/selection.rs) distinct from `has()`. An existing public instance wins even when there is an alias under the same name.

| First match | Result |
| --- | --- |
| Public non-null service at the requested identifier | Return the same object |
| Public non-null service at the first alias target | Return that object without following another alias |
| Resolved identifier is `service_container` | Return the container |
| Factory at the resolved identifier | Invoke it with the container, resolved identifier and original invalid-reference behavior |
| No match | Check [optional lookups](#optional-service-lookups), then use PHP `Container::make()` for construction, circular references and errors |

The [native method](src/dependency_injection/lookup/direct.rs) checks argument slots, the receiver class and the original array properties. The builder and generated service readers share its layout checks. The request cache holds class metadata and property offsets. A different receiver class triggers a fresh check. Rust resolves the current public instance, one alias and the current factory using borrowed slots. It releases all map borrows before running any user code.

The [factory handler](src/dependency_injection/lookup/direct/factory.rs) resolves the closure's function, called scope and bound object for this call only. It checks the three argument modes and passes the receiver, resolved identifier and original behavior to Zend. The VM copies the arguments before a callback can reset the container, replace a factory or suspend a fiber. Reference parameters, trampolines, generators and deprecated functions use PHP's normal call semantics. The [Zend bridge](src/zend_bridge.c) exposes PHP’s scalar conversion rules and the static maker slot. [Rust](src/dependency_injection/lookup/scoped.rs) checks which arguments need conversion, chooses the private readers and validates factory results.

An uninitialized maker, a lazy receiver, custom properties, an unusual alias or callable and whole-map references use the [scoped PHP implementation](../src/Symfony/Component/DependencyInjection/Container.php). This can add a private frame to the trace. [Construction](#starting-service-construction) now selects the source in Rust. PHP runs callbacks and performs cleanup.

The [Rust lookup](src/values/string_slot.rs) serves DI and Config. It preserves raw nulls and references so each caller can apply its own rules. On 64-bit builds it checks the layout of a mixed array, reads the first bucket index and checks the index against the used slots. A matching key pointer identifies the entry. The preloaded service lookup follows [links in the current table](#scoped-calls-and-shared-service-lookups). The other readers delegate a collision to Zend. PHP resolves integer keys, unhashed strings, equal strings at different addresses and other array layouts.

A normal release build supplies the public method through the internal trait. Preload and debug builds keep the PHP method. The [Rust lookup](src/dependency_injection/lookup.rs) supports both the standard call and PHP 8.5's frameless call. It first checks the method, declaring class and property layout, then caches the positions for this request only. A direct object hit returns before either of the other maps is read. After a miss the [same selection rule](src/dependency_injection/selection.rs) uses that result and resolves at most one alias.

For the preloaded lookup, only the receiver class, method identity and three checked property positions survive a call. PHP NTS uses its single executor. PHP ZTS uses thread-local storage. Request startup and final deactivation both clear this metadata. Every call reads the live maps, so replacement, reset and reentry cannot reuse a previous service, factory or bucket address.

| Result of `symfony_rust_container_lookup()` | Action inside `Container::get()` |
| --- | --- |
| Object | Return the existing instance or container |
| String | Read the current factory using the resolved ID and call it or the original maker in the public frame |
| False | Use separated map reads for custom hooks, lazy receivers, uninitialized maps or unusual values |

The PHP adapter can also run without the new entry point, including with the extension absent or loaded late. The older native helper is still registered for previous adapters. The second parameter retains `self::EXCEPTION_ON_INVALID_REFERENCE` as its reflected default. As with the availability methods, reflection exposes the internal trait and a native method has no PHP source location. The PHP trait indents the doc comment by four extra spaces.

The PHP and native doc comments add `@psalm-overload (string $id): object`. Psalm 7.46.0 resolves `self` in the trait without the default constant inherited by the container. The overload covers calls that omit the behavior. Calls with an explicit behavior retain the conditional return type from `ContainerInterface`. A focused comparison with `8c9fb26a65` matched on 17 calls, including named arguments, unpacking and seven deliberately invalid uses of potentially nullable services. No runtime parameter, default or return type changed.

### Scoped calls and shared service lookups

The [Rust adapter](src/dependency_injection/lookup/scoped.rs) handles the uncommon calls to `get()`, `has()` and `initialized()` that need conversion or a private method. A missing identifier raises the original argument error. The adapter detaches references before conversion, checks the identifier before the optional behavior and leaves surplus positional arguments untouched. A string conversion can call user code and replace a service. Selection reads the maps after conversion. The [numeric key check](src/dependency_injection/runtime_locators.rs) also serves optional lookups, where inserting a numeric loading key can change the next array index.

For custom properties, references to whole maps or a lazy receiver, Rust finds the private instance method on the declaring class. It checks both the receiver and the method scope before asking Zend to invoke it. A subclass can declare a private method with the same name. The [generated locator](src/dependency_injection/lookup/arguments.rs) now uses the same scope checks. A factory returning by reference still gives the caller a value. A pending exception takes precedence over a return type error. The private fallback can add a frame to a backtrace. Ordinary factory calls retain the public `get()` frame.

The [preloaded adapter](src/dependency_injection/lookup.rs) reads the live service table on every call. On 64-bit builds the [array reader](src/values/string_slot.rs) verifies the capacity and mask of a mixed table, then checks each bucket index against the number of used slots. When two keys share a bucket index but have different hashes, it follows the next link. Equal hashes with different key addresses require Zend’s string comparison. A direct hit returns a counted object. References, other values and missing entries continue through normal resolution. The adapter stores no service, key, bucket address or bucket index between calls.

#### Verification of scoped calls

The [upstream DI suite](../src/Symfony/Component/DependencyInjection/Tests) matched by test name, assertion count and skip status across PHP, the [previous build](https://github.com/taciclei/symfony/commit/b68843be669a8e7bfa01f3befb8715147c6794f7) and the [new build](https://github.com/taciclei/symfony/commit/5bfe774ea3fdd957516fc39693c5770e861313ce) with and without preload on PHP 8.5.6 NTS. All runs had 2,247 tests, 4,974 assertions and ten optional skips. Another 97 focused tests passed 488 assertions. PHP 8.5.14 debug, ZTS and AddressSanitizer builds repeated the PHP and extension comparisons in both modes. The sanitizer runs used the system allocator and disabled leak detection.

An isolated build requested an absent private reader for `get()` and exchanged the two availability readers. The ordinary DI suite reported 253 errors and 14 failures. The original and focused suites missed that fault with preload. A separate build that stopped at the first collision failed [ContainerTest::testCaseSensitivity](../src/Symfony/Component/DependencyInjection/Tests/ContainerTest.php), [ContainerBuilderTest::testUninitializedReference](../src/Symfony/Component/DependencyInjection/Tests/ContainerBuilderTest.php) and the [numeric and binary lookup check](tests/ContainerServiceSelectionTest.php) with preload. The live key comparison also detected the fault.

Local probes compared 4,800 service scenarios, 85,248 changing keys, 24,000 property access sequences and 23,104 availability scenarios with pinned PHP. They also compared 6,393 retrieval and 1,020 availability observations from strict and weak calls with the preceding extension. These checks ran with OPcache off, on, with preload and with tracing JIT with and without preload. An extra probe ran 32,768 lookups per build and startup mode while alternating packed and mixed arrays, removing entries and replacing objects. It checked shadowing, conversions that change services, reference returns and exceptions. Each persistent FPM worker matched on 61,440 lookups and 128 collection checks.

The integration runner matched 9,015 cases at ordinary startup and 9,303 with preload, including 783 Config and 2,806 HttpKernel cases. HttpFoundation matched 2,425 original tests with the same 14 skips. Installation, the cached controller and rollback passed with Doctrine ORM, Twig and SQLite in both modes. The native Composer package required the extension and kept the other 28 locked packages unchanged.

#### Measurements of scoped calls

The [paired report](PERFORMANCE.md#container-service) measures 20 service operations and 26 [availability queries](PERFORMANCE.md#container-availability) at ordinary startup and with compiler preload. The separate [three-way comparison](performance/container-scoped-comparison.csv) uses PHP at `42c5c3beed`, the previous extension at `b68843be66` and `5bfe774ea3` on macOS arm64 with PHP 8.5.6 NTS, CLI OPcache enabled and JIT off. It rotates all six orders three times and uses the [compiler preload](preload/di-compiler.php). Compatibility checks shared the machine. Both [retrieval](benchmarks/container-service.php) and [availability](benchmarks/container-availability.php) use 150,000 calls per case per round.

| Workload | Faster than PHP | Faster than previous | Median time saved vs PHP | Median time saved vs previous |
| --- | ---: | ---: | ---: | ---: |
| Service retrieval | 20/20 | 9/20 | 34.06% | -0.09% |
| Service retrieval with preload | 18/20 | 4/20 | 21.19% | -0.56% |
| Availability | 26/26 | 3/26 | 50.01% | -0.79% |
| Availability with preload | 26/26 | 8/26 | 38.07% | -0.18% |

An ordinary shared lookup with the default behavior took 28.48 ns against 36.55 ns for PHP. With preload it took 36.86 ns against 36.39 ns for PHP and 36.67 ns for the preceding extension. The preloaded overlap between an alias and a public service also took 0.37% longer than PHP. These cases remain open. A prototype that remembered the last bucket position required a second check of the live key and lost 17 of 20 cases against the previous build. It was discarded.

The 15-round paired report measured 27.39 ns against 35.55 ns for PHP on the [ordinary shared lookup](PERFORMANCE.md#container-service), saving 22.95%. With [preload](PERFORMANCE.md#container-service-preload) the same call took 35.55 ns against 35.45 ns for PHP, a loss of 0.27%. The [application with Doctrine and Twig](PERFORMANCE.md#bundle) saved 7.56% on ten warm CLI requests and 8.57% on ten FPM requests. Cold startup improved by 1.34%. Warm CLI startup took 9.05% longer, FPM startup 1.67% longer and ten cold requests 0.87% longer. These application results include the entire extension.

The [preloaded generated locator](PERFORMANCE.md#container-locator-preload) also recorded a small loss for the PHP-only cached type read (26.111 ns against 26.099 ns). The custom callback saved 18.45% in ordinary mode and 18.76% with preload. The [Config array cases](PERFORMANCE.md#config-arrays) exercise the other reader of the shared lookup. All 18 measured less time with the extension.

The following local workload cycles through a fixed set of identifiers. A container holds 512 distinct objects under `cart.service.0` through `cart.service.511`. For each set size, the first identifier is 217 and each next index advances by 303 modulo 512. The loop cycles through those keys for 500 warmup calls and 250,000 timed calls, including key selection. Every lookup uses the default behavior. Identity checks follow the timed loop. Times are median nanoseconds per call with preload.

| Distinct services | PHP | Previous | Rust | Saved vs PHP | Saved vs previous | Faster pairs vs previous |
| ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| 1 | 41.00 | 40.95 | 40.80 | 0.49% | 0.39% | 14/18 |
| 2 | 41.15 | 40.98 | 40.87 | 0.68% | 0.26% | 11/18 |
| 8 | 46.37 | 48.08 | 45.91 | 0.98% | 4.51% | 18/18 |
| 64 | 49.72 | 51.55 | 49.07 | 1.29% | 4.81% | 18/18 |
| 512 | 50.72 | 52.77 | 50.53 | 0.36% | 4.24% | 18/18 |

### Retrieval checks

#### Native method and earlier PHP adapter

At [`0d46afc029`](https://github.com/taciclei/symfony/commit/0d46afc02908dbccd4313dffc3f2873d0c14095f), the [original suite](../src/Symfony/Component/DependencyInjection/Tests) matched in PHP and native modes with and without preload. Each run had 2,247 tests, 4,974 assertions and the same ten optional skips. The 30 targeted cases matched with 215 assertions in each configuration and on PHP 8.5.14 debug, ASan and ZTS builds. A separate extension build returned null instead of the container for its own identifier. That build caused nine errors and one failure in the original suite and two failures in the selection tests. No PHP code or existing test changed.

The integration runs matched on 9,015 cases in ordinary mode and 9,303 with preload. The cached MVC application with Doctrine and Twig also matched in both modes. That application alone missed the fault on the container's own identifier. A second isolated build returned the container in place of a service that needed construction. With that build, both MVC runs failed at the first call to `addSubscriber()` on the wrong object. Keep the DI suite and the MVC check together.

Comparisons with the preceding extension checked 6,393 lines of arguments, types, reflection data, warnings and exceptions per configuration. The outputs matched with OPcache off, with CLI OPcache, with preload, with tracing JIT and with tracing JIT plus preload. Comparisons against stock PHP also covered 4,800 service scenarios, 85,248 lookups of changing keys and 61,440 calls per persistent FPM worker in each startup mode.

A separate checkout of the [older PHP trait](https://github.com/taciclei/symfony/blob/faaf6d19e96b3e2f438cd330db9df21a56e6ef99/src/Symfony/Component/DependencyInjection/Internal/ContainerAvailability.php) ran the original DI suite and 30 supplementary tests without the extension, with the preceding extension and with this build. The original suite matched in all six runs. Both extensions passed all 30 supplementary tests in ordinary mode. The old PHP fallback adds `getServiceScoped()` to the factory trace without the extension. Preloading that old trait with either extension adds `symfony_rust_container_service()` to the trace. In those configurations the existing stack test fails. Use the current trait and restart preloaded workers to get the direct factory frame. The same test passes in all four configurations of the current fork.

#### Earlier verification

The [additional cases](tests/ContainerServiceSelectionTest.php) include a suspended factory that loses its own map, a live reference to an alias, a non-shared service and calls to the parent method. The [tracing JIT check](integration/container-service.php) alternates a normal receiver, a subclass with hooked fields and one that returns a different service map on its second magic read. A single combined property and offset fetch leaked temporary arrays on PHP 8.5.14 debug with tracing JIT. Storing the map in a local variable before indexing it removed those reports in both adapters.

[ContainerServiceSelectionTest](tests/ContainerServiceSelectionTest.php) verifies that an ordinary factory sees `get()` immediately before its caller for both direct and aliased lookups. At `cb87616a2a`, PHP inserted a private lookup frame and preloaded builds could insert a native helper frame. Both paths now pass with or without the extension, including OPcache preload. The [integration loop](integration/container-service.php) passed 4,096 iterations in PHP 8.5.14 debug with tracing JIT, without a leak report. Keeping each map read in `getServiceEntry()` matters here. Combining the property and offset reads in the adapter reproduced retained magic-property values on that build.

The unchanged DependencyInjection suite matched on 2,247 tests and 4,974 assertions including ten optional skips. The additional suite passed seven tests with 85 assertions. An isolated build that ignored aliases in the Rust selector failed three original tests and four additional tests with and without preload. The integration comparison also matched 2,806 HttpKernel cases and 112 lifecycle cases per backend.

Local comparisons against the pinned interpreter covered 4,800 service scenarios and 6,393 recorded argument and return observations per configuration. An additional replay of 85,248 identifiers tested array growth, removals, packed keys and dynamically constructed binary identifiers across PHP and native modes. A private FPM worker per backend processed 64 requests of 960 service cases with 128 garbage collection checks per configuration. The three workers matched both with and without preload. The cached controller pilot matched four cache phases across four backend sequences with Doctrine ORM, SQLite and Twig unchanged.

The 4,800 service scenarios were repeated with `9aa735c9f3`. They matched the original interpreter at ordinary startup and with preload, including a second run of each with tracing JIT enabled on the fork. Enabling an aggressive tracing JIT on the reference itself changed 16 property-hook traces. The reference interpreter and all four runs of the fork kept the same order. The debug and AddressSanitizer builds each passed the 19 service selection, availability and optional lookup cases in all four startup configurations. The full DI, HttpKernel, EventDispatcher and lifecycle comparisons matched with and without preload.

At `316273f0f6`, the [selection](tests/ContainerServiceSelectionTest.php), [availability](tests/ContainerAvailabilityTest.php) and [optional lookup](tests/ContainerOptionalServiceTest.php) suites passed 19 tests and 168 assertions under PHP 8.5.14 debug, AddressSanitizer and ZTS CLI builds, with and without preload. The ZTS checks exercise the thread-local code in a single CLI thread. They do not measure concurrent requests.

The local comparison with `42c5c3beed` matched 4,800 service scenarios and 85,248 identifier queries per mode, including tracing JIT on PHP 8.5.6. It also matched 64 requests of 960 service cases per persistent FPM worker for PHP, the fallback and the extension in each startup mode. The [factory stack check](tests/ContainerServiceSelectionTest.php) ran unchanged in all four PHP and extension configurations.

### Retrieval measurements

#### Native get handler

The [three-way measurements](performance/container-get-comparison.csv) compare PHP at `42c5c3beed`, the [preceding extension](https://github.com/taciclei/symfony/commit/d6fabd5269e9e98bec3554be5d7a958453db958c) and the Rust handler at `0d46afc029`. PHP 8.5.6 NTS on macOS arm64 used CLI OPcache with JIT off. Each of the six execution orders ran three times, with 150,000 calls per retrieval case and 10,000 per recovery case. The preloaded run includes only Container and EventDispatcher. Other validation processes shared the machine. Times below are median nanoseconds per call.

| Startup | Operation | PHP | Previous extension | Rust handler | Time saved vs PHP |
| --- | --- | ---: | ---: | ---: | ---: |
| Ordinary | Shared service, default argument | 38.142 | 30.066 | 28.923 | 24.17% |
| Ordinary | Alias | 63.97 | 39.17 | 38.61 | 39.63% |
| Ordinary | Factory | 110.15 | 80.53 | 77.52 | 29.63% |
| Ordinary | Successful method | 229.850 | 158.102 | 165.435 | 28.02% |
| Preloaded | Shared service, default argument | 36.176 | 36.098 | 36.250 | -0.21% |
| Preloaded | Factory | 103.22 | 87.07 | 88.82 | 13.95% |

Against PHP, 39 of 40 retrieval medians and all 20 recovery medians fell. Against the preceding extension, 26 of 40 retrieval medians and four of 20 recovery medians fell. The largest ordinary recovery increase was 4.64% for a successful method.

The paired report uses 15 alternating rounds of 150,000 calls for retrieval. [Ordinary startup](https://github.com/taciclei/symfony/blob/01b6715c3202cf80ab25464f950c1a1461e7be61/rust/PERFORMANCE.md#container-service) saved 24.04% for a shared service with the default argument (35.404 to 26.894 ns), 36.60% for an alias and 27.11% for a factory. With [compiler preload](https://github.com/taciclei/symfony/blob/01b6715c3202cf80ab25464f950c1a1461e7be61/rust/PERFORMANCE.md#container-service-preload), that shared service took 35.403 ns against 35.201 ns in PHP. Rust won eight of 15 pairs, with no clear gain for this call. The remaining 19 preloaded cases had lower medians.

For [FrameworkBundle with PHP Doctrine and Twig](https://github.com/taciclei/symfony/blob/01b6715c3202cf80ab25464f950c1a1461e7be61/rust/PERFORMANCE.md#bundle), ten requests took 0.934 ms against 0.994 ms in a persistent FPM worker and 0.923 ms against 1.009 ms in warm CLI. The cold batch, warm CLI boot and FPM boot took 1.43%, 6.58% and 4.85% longer respectively. These application measurements include all active components.

#### One lookup of the live service map

[All 720 sets of measurements](performance/service-slots.csv) compare PHP at `42c5c3beed`, the previous extension at `d5bad021a4` and the Rust lookup at `316273f0f6`. The [benchmark](benchmarks/container-service.php) uses 20 calls in each startup mode. Each round runs all three versions with 150,000 calls per case. The 18 rounds cover all six execution orders three times. The host ran PHP 8.5.6 NTS on macOS arm64, with CLI OPcache enabled and JIT off. Preload includes Container and EventDispatcher.

Times are median nanoseconds per call. The last column counts rounds in which the new extension took less time than PHP.

| Startup | Call | PHP | Previous extension | New extension | Time saved vs PHP | Faster rounds |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| Ordinary | `shared` | 36.92 | 30.95 | 30.47 | 17.47% | 18/18 |
| Ordinary | `default shared` | 36.79 | 28.85 | 28.85 | 21.59% | 18/18 |
| Ordinary | `alias` | 59.28 | 39.33 | 37.65 | 36.48% | 18/18 |
| Ordinary | `factory` | 103.89 | 73.68 | 72.77 | 29.96% | 18/18 |
| Ordinary | `empty` | 166.93 | 30.83 | 30.91 | 81.49% | 18/18 |
| Preloaded | `shared` | 36.64 | 38.84 | 35.72 | 2.50% | 12/18 |
| Preloaded | `default shared` | 36.93 | 39.17 | 36.40 | 1.45% | 13/18 |
| Preloaded | `overlap` | 36.71 | 38.51 | 36.18 | 1.45% | 16/18 |
| Preloaded | `binary` | 36.62 | 38.56 | 36.12 | 1.35% | 13/18 |
| Preloaded | `alias` | 59.50 | 47.61 | 45.82 | 23.00% | 18/18 |
| Preloaded | `factory` | 104.16 | 91.53 | 89.67 | 13.91% | 18/18 |

The new extension had lower medians than PHP for all 20 calls in each mode. The four preloaded direct hits improved against the previous extension in every round. Their median advantage over PHP was below one nanosecond each and varied across rounds. The ordinary empty-container lookup took 0.08 ns longer than the previous extension and was faster in nine of 18 rounds. These figures describe individual calls on this host. The [public call report](PERFORMANCE.md#container-calls) includes its own loop overhead. It measured 56.35 ns for the original PHP call, 42.93 ns with the extension and 84.01 ns on the branch without the extension. The fallback still pays for the PHP adapter and separate map reads.

#### Earlier shared property positions

At `45323f4baf` the container and [request format reader](HTTP_FOUNDATION.md#inherited-request-formats-and-bulk-writes) share the [protected array checks](src/values.rs). Only the positions are reused. Each lookup reads the current entries and the PHP adapter invokes the factory in the public method. The call to the optional helper stays inside the existing extension and function guards.

[All 600 pairs](performance/service-positions.csv) compare the [same 20 calls](benchmarks/container-service.php) with `42c5c3beed` at ordinary startup and after preloading Container and EventDispatcher. The run used 15 alternating rounds of 150,000 calls per case on PHP 8.5.6 NTS, macOS arm64, CLI OPcache enabled and JIT off. Values are median nanoseconds per call.

| Call | PHP | Rust | PHP preloaded | Rust preloaded | Preloaded time saved vs PHP |
| --- | ---: | ---: | ---: | ---: | ---: |
| `shared` | 36.56 | 31.05 | 35.82 | 38.64 | -7.87% |
| `default shared` | 36.69 | 29.08 | 36.46 | 38.86 | -6.57% |
| `alias` | 59.32 | 39.38 | 58.49 | 46.84 | +19.93% |
| `factory` | 104.66 | 74.12 | 102.81 | 91.62 | +10.88% |

The extension had lower medians in 20 of 20 ordinary calls and 16 of 20 preloaded calls. Four preloaded direct hits (`shared`, `default shared`, `overlap` and `binary`) cost 2.07 to 2.82 ns more than PHP. This difference exceeds the one in the earlier run below. The public call in [the component report](PERFORMANCE.md#container-calls) includes its own benchmark loop.

#### Earlier native preload selection

[All 1,240 pairs of measurements](performance/service-lookup.csv) compare `9aa735c9f3` with `42c5c3beed`. The [service probe](benchmarks/container-service.php) ran 31 alternating rounds of 150,000 calls per case, on PHP 8.5.6 NTS and macOS arm64 with CLI OPcache enabled and JIT off. Preloaded runs loaded Container and EventDispatcher before startup. Values are median nanoseconds per call.

| Call | PHP | Rust | PHP preloaded | Rust preloaded | Preloaded time saved vs PHP |
| --- | ---: | ---: | ---: | ---: | ---: |
| `shared` | 35.63 | 30.19 | 35.36 | 35.73 | -1.05% |
| `default shared` | 35.37 | 28.06 | 35.61 | 35.99 | -1.07% |
| `overlap` | 35.54 | 30.08 | 35.40 | 35.55 | -0.42% |
| `binary` | 35.40 | 29.98 | 35.41 | 35.47 | -0.17% |
| `alias` | 57.67 | 38.15 | 57.30 | 44.79 | +21.83% |
| `factory` | 102.15 | 72.42 | 101.52 | 87.54 | +13.77% |
| `aliased factory` | 103.18 | 74.52 | 102.32 | 89.61 | +12.42% |
| `declared` | 231.53 | 169.14 | 231.25 | 181.55 | +21.49% |
| `missing` | 169.29 | 38.96 | 165.83 | 132.40 | +20.16% |

The extension had lower medians on all 20 calls at ordinary startup and 16 of 20 with preload. All four small regressions involve an immediate hit in the services map. The largest difference was 0.38 ns per call. Treat these as near ties. The separate [public call](PERFORMANCE.md#container-calls) includes its own harness overhead.

Compared with the earlier 15-round sample below, preloaded access to a shared service fell from 63.8 to 35.7 ns and a factory call fell from 216.6 to 87.5 ns. These comparisons use two separate runs. The paired comparison against stock PHP above is the basis for the gain counts.

#### Direct PHP factory calls before native preload selection

[Paired measurements after restoring the factory stack](performance/service-frames.csv) compare `42c5c3beed` and `f9f3199808` on PHP 8.5.6 NTS, macOS arm64, CLI OPcache enabled, JIT off. The [service benchmark](benchmarks/container-service.php) ran 15 alternating rounds of 50,000 calls per case, first at ordinary startup and then with Container and EventDispatcher preloaded. The table shows median nanoseconds per call.

| Call | PHP | Extension | PHP with preload | Extension with preload |
| --- | ---: | ---: | ---: | ---: |
| `shared` | 36.3 | 31.0 | 36.5 | 63.8 |
| `default shared` | 35.7 | 29.0 | 36.7 | 64.0 |
| `alias` | 58.5 | 39.4 | 59.3 | 139.5 |
| `factory` | 104.9 | 74.1 | 104.3 | 216.6 |
| `aliased factory` | 105.9 | 77.0 | 105.2 | 218.7 |
| `declared` | 234.8 | 176.9 | 235.7 | 315.5 |
| `missing` | 173.4 | 40.6 | 170.0 | 266.9 |

At ordinary startup the extension had a lower median on 20 of 20 cases. With preload it had a lower median on 0 of 20. At that revision the PHP trait paid for separate reads on the preloaded path. Each read releases temporary arrays from magic properties before the next lookup. Calling a factory through the former native helper would introduce an additional stack frame. The ordinary release build retains the native trait.

#### Earlier service comparisons

The historical preload timings below used the previous native lookup helper. Current ordinary startup and fallback samples are in the [public call report](PERFORMANCE.md#container-calls).

The [runner](tools/benchmark-json-controller.py) accepts `--container-service`. The [benchmark](benchmarks/container-service.php) verifies identity before and after the timed calls. CI records individual samples and keeps reports for service queries and availability separate.

On macOS arm64 with PHP 8.5.6 and OPcache, a first run under concurrent load showed lower wall time medians in 15 of 20 cases over 15 rounds of 62,000 lookups. Shared, binary, skipped, aliased factory and default shared had higher medians. A longer run used 31 alternating rounds of 286,000 calls per case against the same pinned PHP. The first four measurement columns show that run without preload. The last two columns show user CPU time savings from a separate 24-round comparison of 62,300 calls per case with and without preload. Small differences and closely split rounds require independent confirmation.

| Lookup | PHP ns | Extension ns | Time saved | Faster rounds | CPU saved | CPU saved with preload |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| empty | 328.76 | 259.73 | 21.00% | 24/31 | 18.10% | 12.95% |
| own | 116.62 | 59.53 | 48.95% | 28/31 | 46.31% | 39.00% |
| shared | 63.40 | 58.03 | 8.46% | 14/31 | 14.91% | 6.63% |
| overlap | 64.75 | 55.16 | 14.82% | 20/31 | 13.24% | 3.96% |
| alias | 115.76 | 68.71 | 40.64% | 28/31 | 31.47% | 27.32% |
| self | 126.21 | 74.26 | 41.16% | 28/31 | 32.04% | 27.36% |
| declared | 438.31 | 389.83 | 11.06% | 22/31 | 10.34% | 8.99% |
| lazy | 502.34 | 453.70 | 9.68% | 21/31 | 8.52% | 6.94% |
| skipped | 354.78 | 297.93 | 16.02% | 24/31 | 13.63% | 11.84% |
| factory | 206.87 | 145.63 | 29.61% | 25/31 | 30.35% | 23.85% |
| aliased factory | 220.58 | 136.02 | 38.34% | 25/31 | 25.51% | 20.70% |
| missing | 335.75 | 284.92 | 15.14% | 22/31 | 16.08% | 14.04% |
| unknown | 339.73 | 283.63 | 16.51% | 22/31 | 13.71% | 12.84% |
| numeric | 112.68 | 74.44 | 33.94% | 27/31 | 31.92% | 25.33% |
| binary | 72.47 | 58.33 | 19.51% | 21/31 | 18.13% | 3.46% |
| null | 353.00 | 258.20 | 26.85% | 24/31 | 13.74% | 12.00% |
| default alias | 117.33 | 67.49 | 42.48% | 26/31 | 39.01% | 26.89% |
| default shared | 71.83 | 68.19 | 5.07% | 19/31 | 26.13% | 2.20% |
| default own | 126.41 | 65.30 | 48.34% | 30/31 | 48.05% | 36.21% |
| default declared | 439.94 | 424.66 | 3.47% | 20/31 | 12.90% | 8.62% |

Availability also showed lower medians in all 26 wall time comparisons over 15 rounds of 150,000 calls. The earlier [Linux run on 8c9fb26a65](https://github.com/taciclei/symfony/actions/runs/50783407018/job/156715843848) recorded three slower availability cases for the container itself, a shared instance and a binary identifier. That run preceded the shared lookup optimization. Timing the full application remains a separate check.

On [Linux at `ada6449fd7`](https://github.com/taciclei/symfony/actions/runs/50788408417/job/156732842823), all 20 service lookups had lower median elapsed time than the pinned PHP implementation across 11 rounds. The reductions ranged from 17.3% to 58.5%. The 26 availability cases also had lower medians across seven rounds, with reductions from 24.8% to 62.4%.

### Storefront with service retrieval

The [cached controller benchmark](benchmarks/cached-controller.php) ran 31 rounds of 54 sequences of 18 requests on each backend. Median elapsed time without preload fell from 10.698 to 10.042 ms per sequence. With preload it rose from 4.417 to 4.773 ms.

A second local comparison rotated pinned Symfony, the previous extension at `8c9fb26a65` and this revision. Each of 21 rounds exercised the same storefront for 41 warm sequences after three warmups. The response, database transcript and route cache digests matched across the three builds. The table shows median milliseconds per 18 requests and counts how often the new revision was faster in paired rounds. CPU includes user and system time.

| Preload | Clock | Pinned PHP | Previous | Current | Faster than PHP | Faster than previous |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| Off | CPU | 4.350 | 3.993 | 3.859 | 16/21 | 9/21 |
| Off | Wall | 5.176 | 4.568 | 4.845 | 13/21 | 7/21 |
| On | CPU | 5.656 | 5.235 | 5.067 | 16/21 | 8/21 |
| On | Wall | 10.142 | 9.661 | 9.316 | 13/21 | 10/21 |

The loaded host produced conflicting elapsed time results. Without preload the new code was 6.08% slower than the previous extension by median wall time in the second comparison, despite lower median CPU time. The direct lookup measurements give stronger evidence for the selector than the application timings. The cross-platform application performance target remains open.

### Standalone service example

A private Cargo consumer used the same selection source for a shared service, a single alias, a factory and a request for the container. The extracted 0.0.19 workspace passed 142 tests and 20 examples offline. The separate package consumer verified the same output. PHP objects and callback invocation remain in the extension and the PHP runtime.

## Service availability

[Container](../src/Symfony/Component/DependencyInjection/Container.php) now uses [Rust handlers](src/dependency_injection/lookup/checks.rs) for `has()` and `initialized()`. Both queries resolve one alias, even if a service is stored under the requested name. A null entry counts as absent. The [shared lookup](src/values/string_slot.rs) preserves binary keys and delegates integer conversions and collision chains to Zend. No factory, file or service method runs during either check.

| Target after one alias | has | initialized |
| --- | --- | --- |
| `service_container` | true | false |
| Stored public instance, including an uninitialized lazy object | true | true |
| File or method declaration only | true | false |
| Only a factory or private instance, or unknown | false | false |

The [shared rule](src/dependency_injection/availability.rs) takes callbacks for the storage and declaration checks. A successful lookup stops further reads. The [Rust handlers](src/dependency_injection/lookup/checks.rs) borrow the current alias and public service maps. Only `has()` reads the file and method maps. The handlers retain no services, alias targets or results. Every query after a set, a failed construction or a reset reads the new state.

The [request cache](src/dependency_injection/lookup.rs) records checked method identities and property offsets. The handlers verify the receiver class before reusing those offsets. During preload, the adapter accepts only a public container method with the expected name, scope and parameter count. Temporary closure and trampoline addresses never enter the cache. The [shared Rust code](#scoped-calls-and-shared-service-lookups) asks Zend to convert arguments and invoke the private PHP readers for custom access, lazy receivers and unusual values. These calls occur after Rust releases all borrows of the maps.

The [PHP trait](../src/Symfony/Component/DependencyInjection/Internal/ContainerAvailability.php) supplies the same signatures with the extension off, during preload, with a temporary module and on a debug VM. An ordinary persistent release build registers the methods directly. Preloaded calls reuse the receiver and the typed identifier from the caller. The adapter verifies its scope and method name before remembering a method, and keeps no closure copy. Lazy containers, uninitialized or replaced properties, hooks, references to whole maps and non-string aliases use the private PHP methods in Container scope.

The trait is visible through `class_uses()`. The direct methods report `isInternal()` and have no PHP source location. The PHP trait indents the doc comment on `initialized()` by four extra spaces. A comparison of positional, extra, named and missing arguments, scalar coercion, strict calls, closures and reflection agreed after normalizing that indentation. Calling a public override still enters the subclass. Calling a parent method uses the container implementation.

### Validation

The Rust handlers matched the previous extension on 510 observations each in strict and coercive mode, including errors, references, parent callables and reflection. The 23,104 service sequences matched the pinned interpreter with OPcache off, on and preloaded, and with tracing JIT on the fork in both startup modes. In PHP-FPM each worker handled 64 requests of 361 sequences and 128 checks that services could be collected. The three backends returned identical results with and without preload.

A separate build that deliberately skipped alias resolution failed the original `ContainerTest::testAlias` and `ContainerTest::testInitialized` and three additional availability cases in both modes. The working build passed the unchanged DI suite with 2,247 tests, 4,974 assertions and the same ten optional skips. PHP 8.5.14 debug, AddressSanitizer and ZTS CLI builds matched on 19 focused tests and 168 assertions with and without preload. The late-load check installed the extension in a running CLI process and verified the same container before and after reset.

The [six additional cases](tests/ContainerAvailabilityTest.php) cover alias precedence, cycles, factories, files, service identity, lazy objects, references, hooks, public signatures, failed construction and reset. In a separate build, ignoring the alias caused two original and three additional tests to fail both with and without preload. All existing tests and fixtures stayed unchanged.

The complete original DI suite matched on 2,247 tests and 4,974 assertions including the same ten optional skips. Both backends passed ordinary and preloaded runs on PHP 8.5.6 and a PHP 8.5.14 debug build. The pinned Container was loaded through the existing Composer loader for the standalone reference check. An extra autoloader changes the resource count in ContainerBuilderTest. The full integration runs matched on 288 EventDispatcher, 1,709 Routing, 2,806 HttpKernel and 105 lifecycle tests. The broader boundary suite passed 4,198 tests and 45,945 assertions per backend.

Use the [integration runner](tools/test-event-dispatcher-integrations.py) settings for CLI OPcache. The DI suite rewrites generated files during a single run. With `opcache.revalidate_freq=0` and `opcache.file_update_protection=0`, pinned PHP and the PHP adapter both reported the same error and five failures in AbstractKernelTest on PHP 8.5.6. With the runner's two-second file update protection, pinned PHP and both adapters passed.

The [hook regression check](integration/container-availability.php) alternates a normal container, a child with four hooked maps and a child using magic access for 4,096 iterations. On PHP 8.5.6 tracing JIT, the pinned implementation and the first adapters sometimes skipped a getter when testing a nested offset. The PHP fallback now fetches each property before testing its offset. The second alias read stays separate so a getter can change its answer. The check runs with tracing JIT requested by the integration runner. The scoped PHP methods pass the map name to a private helper. Dynamic property lookup keeps the original `isset` operation on an unset or hooked map and avoids a fixed property offset when the receiver class changes.

A local replay compared 23,104 sequences per configuration, including parent callables, binary and numeric identifiers, aliases to the container, reference changes and invalid alias types. Both final adapters agreed with the pinned interpreter with OPcache off, enabled, preloaded, tracing JIT and tracing JIT with preload. The PHP 8.5.6 pinned JIT run itself differed from its interpreter on the hooked subclass. On the PHP 8.5.14 debug build all three backends agreed with and without tracing JIT and with tracing JIT plus preload. A separate 24,000-call replay of all four properties, including unset fields and throwing hooks, also matched the pinned interpreter. A private FPM worker per backend processed 64 requests of 361 sequences with 128 collection checks per configuration. All three agreed with and without preload.

### Cargo

A private Cargo workspace at 0.0.18 uses the same availability source. Its example checks an alias before service creation, after creation and after reset. The caller supplies storage and declaration lookups. The 23 modules include 20 unchanged extension source files. Debug and release each passed 138 tests. All 19 examples ran offline, and a separate consumer built and ran against the unpacked crate. The PHP application continues to own service instances, Doctrine and Twig.

### Availability measurements

#### Rust handlers and live maps

The [paired report](PERFORMANCE.md#container-availability) measures 26 queries at startup and repeats them [with the standard compiler passes preloaded](PERFORMANCE.md#container-availability-preload). It also runs 20 [service retrieval cases](PERFORMANCE.md#container-service) in both modes. Each case uses 15 alternating rounds of 150,000 calls. The checks distinguish a service that can be created from an instance that already exists.

The [earlier preloaded retrieval report](https://github.com/taciclei/symfony/blob/4b0b4ae87abc048a9104f2eee71c0ceca10a82fa/rust/PERFORMANCE.md#container-service-preload) retained one slower case. With the default second argument, a shared service took 36.440 ns against 36.167 ns in PHP. The extension was faster in six of 15 pairs. A separate 21-round run measured 35.12 ns against 35.02 ns. A prototype that compared the full Zend object type word before copying a service raised that median to 35.52 ns against 35.09 ns, so that revision retained the standard object check. Marking the remaining resolution path as cold still left the default call 0.07 ns behind PHP and reduced the median saving over the 20 cases from 21.21% to 20.52%. The [current lookup](#scoped-calls-and-shared-service-lookups) checks the full type after walking a chain and leaves the remaining resolution path available for frequent misses.

A separate [three-way comparison](performance/container-query-comparison.csv) covers all 92 cases against the pinned PHP implementation at `42c5c3beed`, the preceding extension at `639f48c129` and the Rust handlers at `47c1e33f60`. This comparison preloads Container and EventDispatcher only. Each of the six execution orders runs three times. Both [availability](benchmarks/container-availability.php) and [retrieval](benchmarks/container-service.php) use 150,000 calls per round on PHP 8.5.6 NTS, macOS arm64 with CLI OPcache enabled and JIT off.

The table shows median nanoseconds per call. Faster rounds compare the extension with pinned PHP.

| Startup | Method | Case | PHP | Previous extension | Rust handlers | Time saved vs PHP | Faster rounds |
| --- | --- | --- | ---: | ---: | ---: | ---: | ---: |
| Ordinary | `has()` | `shared` | 43.07 | 24.76 | 24.40 | 43.34% | 18/18 |
| Ordinary | `has()` | `alias` | 47.68 | 30.00 | 28.46 | 40.31% | 18/18 |
| Ordinary | `has()` | `binary` | 43.61 | 25.23 | 25.28 | 42.04% | 18/18 |
| Ordinary | `initialized()` | `shared` | 47.66 | 24.85 | 23.89 | 49.88% | 18/18 |
| Ordinary | `initialized()` | `alias` | 52.98 | 29.16 | 27.91 | 47.32% | 18/18 |
| Ordinary | `get()` | `shared` | 37.02 | 30.73 | 30.55 | 17.49% | 18/18 |
| Ordinary | `get()` | `alias` | 59.68 | 37.88 | 37.73 | 36.78% | 18/18 |
| Preloaded | `has()` | `shared` | 42.99 | 29.57 | 29.26 | 31.95% | 18/18 |
| Preloaded | `has()` | `alias` | 47.37 | 34.43 | 33.47 | 29.34% | 18/18 |
| Preloaded | `initialized()` | `shared` | 47.73 | 29.95 | 29.06 | 39.11% | 18/18 |
| Preloaded | `initialized()` | `alias` | 52.72 | 34.80 | 34.01 | 35.49% | 18/18 |
| Preloaded | `get()` | `shared` | 36.87 | 36.36 | 36.35 | 1.41% | 14/18 |
| Preloaded | `get()` | `alias` | 59.54 | 45.88 | 45.50 | 23.57% | 18/18 |
| Preloaded | `get()` | `default shared` | 36.97 | 36.63 | 36.84 | 0.34% | 13/18 |

In the three-way run, the 52 availability medians fell by 13.52% to 67.18% compared with pinned PHP. The new implementation also took less time than the previous extension in 51 cases. The ordinary binary `has()` check took 0.05 ns longer. Each of the 40 retrieval medians was lower than PHP, with a minimum saving of 0.34%. Compared with the previous extension, 25 retrieval medians increased. The largest difference was 4.05 ns for ordinary lazy service creation. Small differences varied across runs.

#### Earlier availability measurements

The [benchmark](benchmarks/container-availability.php) compares the public methods with pinned PHP on macOS arm64 with PHP 8.5.6 and OPcache. The [runner](tools/benchmark-json-controller.py) accepts `--container-availability`. The table shows wall time medians from 33 alternating rounds of 154,000 queries per case. The workflow retains raw samples.

| Query | Pinned PHP ns | Extension ns | Time saved | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| has empty | 76.62 | 30.92 | 59.65% | 33 |
| init empty | 48.49 | 27.59 | 43.10% | 33 |
| has own | 52.67 | 35.37 | 32.85% | 33 |
| init own | 36.43 | 28.84 | 20.84% | 33 |
| has shared | 48.54 | 33.16 | 31.69% | 33 |
| init shared | 53.81 | 35.35 | 34.32% | 33 |
| has alias | 53.63 | 35.43 | 33.93% | 33 |
| init alias | 59.51 | 36.59 | 38.52% | 33 |
| has self | 56.08 | 36.30 | 35.26% | 33 |
| init self | 40.44 | 29.21 | 27.77% | 33 |
| has lazy | 91.69 | 47.91 | 47.75% | 33 |
| init lazy | 59.75 | 35.98 | 39.77% | 33 |
| has file | 68.12 | 40.64 | 40.34% | 33 |
| init file | 51.99 | 34.67 | 33.30% | 33 |
| has method | 81.41 | 45.54 | 44.06% | 33 |
| init method | 52.41 | 34.74 | 33.71% | 33 |
| has factory | 79.55 | 45.79 | 42.44% | 33 |
| init factory | 52.40 | 34.88 | 33.43% | 33 |
| has missing | 82.38 | 47.41 | 42.45% | 32 |
| init missing | 55.16 | 34.17 | 38.06% | 32 |
| has unknown | 86.37 | 43.01 | 50.20% | 33 |
| init unknown | 58.20 | 34.72 | 40.34% | 33 |
| has numeric | 54.28 | 35.29 | 34.99% | 33 |
| init numeric | 61.27 | 37.86 | 38.21% | 33 |
| has binary | 49.47 | 35.46 | 28.32% | 33 |
| init binary | 54.74 | 36.38 | 33.55% | 33 |

The first implementation passed two arguments across the PHP boundary on every call. Checking whether the container itself was initialized took 26.75% more user CPU time than pinned PHP without preload. Direct methods removed that cost, but passing two arguments during preload left four slower cases. Reusing the typed method frame on preload addressed those four cases.

A second comparison rotated pinned PHP, the preceding extension at `5b6dc3f0e2` and the candidate over 21 rounds of 157,000 queries. These medians use process user CPU time.

| Query | Preload | PHP ns | Previous ns | Extension ns | Time saved vs PHP |
| --- | --- | ---: | ---: | ---: | ---: |
| has empty | Off | 67.34 | 67.18 | 29.38 | 56.38% |
| has shared | Off | 42.94 | 42.64 | 30.66 | 28.60% |
| has alias | Off | 47.10 | 46.99 | 31.45 | 33.22% |
| init alias | Off | 52.57 | 52.29 | 32.15 | 38.85% |
| init own | Off | 32.17 | 32.06 | 27.60 | 14.22% |
| has missing | Off | 72.29 | 72.39 | 42.18 | 41.65% |
| has numeric | Off | 48.10 | 47.85 | 32.89 | 31.61% |
| has empty | On | 76.25 | 76.43 | 37.41 | 50.94% |
| has shared | On | 48.47 | 48.36 | 39.01 | 19.51% |
| has alias | On | 53.45 | 53.39 | 40.18 | 24.82% |
| init alias | On | 59.94 | 59.48 | 41.53 | 30.71% |
| init own | On | 36.41 | 36.73 | 36.32 | 0.24% |
| has missing | On | 82.19 | 82.45 | 51.98 | 36.76% |
| has numeric | On | 54.50 | 54.56 | 41.52 | 23.82% |

All 26 extension medians were lower in both settings. The smallest difference was 0.24% on the preloaded container identity check. Treat that result as a tie. The other comparisons showed lower medians in all 16 exception, 8 kernel, 19 resolver chain, 4 JSON and 23 dispatch cases. Skipping a variadic argument took 3.12% longer. The empty signature and cached named argument took 5.53% and 1.95% longer respectively.

The [Linux run at 16f1e2765d](https://github.com/taciclei/symfony/actions/runs/50781418188/job/156709077608) compared seven rounds per case. The extension reduced median time by 7.20% to 46.06% across the 26 availability queries. Other workloads still have slower cases, including two HTTP, two resolver chain and two named argument scenarios. Routing showed lower medians in 1,102 of 1,102 Linux cases and 1,073 of 1,102 cases in a separate nine-round macOS run under concurrent load. A local nine-round replay after the scoped PHP change retained lower medians for all 26 availability queries. The cross-platform performance check remains open.

### Application check

The cached storefront passed four cache phases across four backend sequences with and without preload. Doctrine ORM, SQLite and Twig remain in the application. This slice changes the two availability queries. It leaves service retrieval, creation, compilation and the rest of the request cycle as they were in the preceding extension.

One preloaded benchmark attempt stopped after an unexpected route reload. A separate timing check reproduced early invalidation in both pinned PHP and the extension. With a two-second delay between starting the cache build and recording the resource, the file no longer had a content hash and its timestamp matched the adjusted metadata timestamp. Symfony then considered that file stale. This is a possible explanation. The failed run did not capture the timestamps. No cache or test settings were relaxed.

The unchanged benchmark completed on repeat. Each of the 31 rounds ran 54 sequences of 18 requests on each backend. These timings include the full application and vary with host load.

| Preload | PHP ms per sequence | Extension ms per sequence | Time saved | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| Off | 6.026 | 5.746 | 4.64% | 22 |
| On | 6.684 | 6.336 | 5.21% | 20 |
