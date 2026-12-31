# HttpKernel

The [kernel](../src/Symfony/Component/HttpKernel/HttpKernel.php) still owns the request stack, controller invocation, exception mapping and response delivery. This first step uses Rust to decide when dispatch is necessary. The pilot still uses a PHP service container, Doctrine ORM and Twig.

## Event selection

The [Rust rule](src/http_kernel/events.rs) takes an event name and consults a live registry. The [extension](src/http_kernel.rs) checks the optimized list and registrations on each call. If either contains the name, the dispatcher retains control of lazy factories, pending removals, sorting and propagation. No listener or PHP object is stored in Rust between calls.

| Stage | Behavior when no registration or cached list exists |
| --- | --- |
| Request | Continue to controller resolution without creating a RequestEvent. |
| Controller | Construct the event and metadata for downstream use. Skip dispatch. |
| Controller arguments | Keep the arguments and metadata. Read the controller again because a resolver can change the earlier event. |
| Response | Keep the original response and run the finish step independently. |
| Finish request | Let the kernel restore the stack in its existing finally block. |
| Terminate | Leave the terminating flag and exception bookkeeping under the kernel's control. |

The optimization requires the standard HttpKernel and EventDispatcher. Subclasses, custom dispatchers, uninitialized data, lazy objects and observed execution retain regular dispatch. View and exception events follow their original path. A listener can install another listener for a later stage, even during a subrequest.

The Zend bridge shares warm listener lookup with the preloaded PHP adapter. Callback dispatch uses a regular Zend call frame. A development build using a frameless call failed an assertion when a listener threw under debug PHP. Keeping a call frame restores exception unwinding before the caller tests the result.

Two other costs appeared during measurement. For scalar replacement in a plain HeaderBag, Rust normalizes up to 128 bytes and PHP performs the array write. Cache-Control, longer names, subclasses and appends use the scoped implementation. PHP reflection skips building an empty parameter list for an anonymous function with no arguments. Custom reflectors and metadata factories retain their calls.

## Validation

Run from the repository root with the documented [build and test runtimes](README.md).

```sh
python3 rust/tools/test-event-dispatcher-integrations.py --routing
python3 rust/tools/test-event-dispatcher-integrations.py --routing --preload
python3 rust/tools/benchmark-json-controller.py --kernel-events --rounds 25 --iterations 7000
```

The [nine additional tests](tests/KernelEventSelectionTest.php) run in the boundary suite and again in the lifecycle suite. The latter also covers the [argument tests](tests/KernelArgumentResolutionTest.php), [controller selection](tests/KernelControllerSelectionTest.php), [defaults and sessions](tests/KernelOptionalArgumentsTest.php), [metadata creation](tests/KernelArgumentFactoryTest.php), the two original integration scenarios and [controller destruction](integration-tests/KernelControllerLifetimeTest.php). Replacing a controller can release its last reference. Its destructor may change the arguments on the event, so the kernel must assign the new controller before reading those arguments. Both modes use the complete original HttpKernel suite. The preloaded backend also checks that the decision changes after listener registration. Making both registry entries mandatory in an isolated extension caused 23 errors and 55 failures in the original suite and three errors and four failures in the new cases, with and without preload. No test was changed for this check.

Local CLI and private FPM comparisons replayed 23,104 event sequences per configuration on pinned PHP, the PHP adapter and the extension. They varied the six listener registrations, changes after warmup, nested requests, controller errors, early responses, termination and propagation. All traces agreed, including CLI with tracing JIT and preload. Repeated registration, dispatch and removal over 131,072 iterations showed no increase in PHP memory usage after warmup in release or debug builds, with and without preload. That check measures Zend memory usage only.

## Local measurements

On macOS arm64 with PHP 8.5.6 and CLI OPcache, each backend ran 25 rounds of 7,000 operations per scenario. The medians below use microseconds per operation. The reference is the [pinned Symfony source](baseline.json).

| Scenario | PHP µs | Extension µs | Time saved |
| --- | ---: | ---: | ---: |
| Plain response | 2.954 | 1.873 | 36.59% |
| Early response | 1.528 | 0.898 | 41.20% |
| Response listener | 3.103 | 2.249 | 27.52% |
| Nested request | 5.628 | 3.638 | 35.35% |
| Handled exception | 4.076 | 2.874 | 29.49% |
| Observed lifecycle | 3.417 | 3.188 | 6.70% |
| Controller listener | 3.177 | 2.220 | 30.12% |
| All six listeners | 3.615 | 3.471 | 4.00% |

The all-listener case is sensitive to preload. With preload it took 1.78% longer in a separate 31-round run and 0.64% less time in a 55-round repeat. The extension won only 33 of those 55 rounds. Treat this case as inconclusive.

The [cached storefront](ROUTING.md#cached-storefront-controllers) replays 18 requests using the PHP container, Doctrine and Twig. Across 31 rounds of 54 sequences per backend the median fell from 3.857 to 3.424 ms without preload and from 3.878 to 3.664 ms with preload. These are local results for this application.

## Controller arguments

The [native resolvers](src/http_kernel/attributes.rs) read the current request attributes at each call. PHP retains the order of the resolver chain, named and disabled resolvers, application callbacks and all error messages. The bridge only reads verified slots on the standard request, parameter bag and argument metadata. Subclasses, lazy objects, hooks on reads and observers use the scoped PHP code.

| Resolver | Work in Rust | Behavior kept in PHP |
| --- | --- | --- |
| [RequestAttributeValueResolver](../src/Symfony/Component/HttpKernel/Controller/ArgumentResolver/RequestAttributeValueResolver.php) | Look up the current value, distinguish missing from null, retain objects, pass through complex types and convert simple scalars. | Variadic guard, overloaded functions, ambiguous conversions, stringable objects, diagnostics and class loading. |
| [VariadicValueResolver](../src/Symfony/Component/HttpKernel/Controller/ArgumentResolver/VariadicValueResolver.php) | Return the existing array with its keys, references and cursor, or an empty result for a missing attribute. | Check that the argument is variadic before accessing the request. Report non-array values including null. |
| [RequestValueResolver](../src/Symfony/Component/HttpKernel/Controller/ArgumentResolver/RequestValueResolver.php) | Defer if any attribute has that name, even null. Otherwise return the same request for its exact type name. | Check subclasses and preserve any autoload side effects and near-miss diagnostics. |

The [conversion rules](src/http_kernel/coercion.rs) accept signed zero-padded controller integers, short decimal strings and unambiguous boolean tokens. PHP converts the integer string `-00` to a positive floating zero and preserves the sign in `-0.00`. Long inputs and exponents keep PHP's weak conversion behavior.

The first calls to `str_contains` and `filter_var` resolve in their original namespace. PHP keeps those bindings across later function declarations. The adapter records which sites used built-ins, separately for the string and boolean checks. The flags have request lifetime. Rust retains no PHP object or listener between calls.

### Resolver validation

```sh
python3 rust/tools/benchmark-json-controller.py --kernel-arguments --rounds 31 --iterations 19000
```

Both [integration commands](#validation) include the unchanged HttpKernel suite and 24 [additional cases](tests/KernelArgumentResolutionTest.php). The runner also checks the three native entry points and [namespace overrides](integration/kernel-argument-hooks.php) in separate processes. Making every attribute appear absent in a local extension copy caused 22 errors and 29 failures in the original suite and two errors and 20 failures in the new cases, with and without preload. All tests stayed unchanged.

Local CLI and FPM checks compared 23,104 sequences per configuration across pinned Symfony, the PHP adapters and the extension. Each FPM worker served 64 requests. The checks covered live changes, reference updates, object collection and class lookup. Separate CLI runs compared 72,048 numeric conversions, including binary floating-point results, warnings and exceptions. All three implementations agreed.

### Resolver measurements

Each backend ran 31 rounds of 19,000 calls with CLI OPcache on PHP 8.5.6, macOS arm64. The [benchmark](benchmarks/kernel-arguments.php) verifies each result and uses the pinned component sources for the reference. The controller combines an integer, the request, a boolean and variadic tags. The first resolver immediately declines a variadic argument in PHP. Its small timing difference is inconclusive.

| Scenario | PHP ns | Extension ns | Time saved |
| --- | ---: | ---: | ---: |
| missing | 97.51 | 84.42 | 13.42% |
| skip variadic | 49.75 | 49.66 | 0.19% |
| int | 260.38 | 108.08 | 58.49% |
| padded | 282.27 | 117.12 | 58.51% |
| negative | 281.15 | 115.63 | 58.87% |
| string | 195.00 | 107.91 | 44.66% |
| float | 262.03 | 108.33 | 58.66% |
| float text | 295.99 | 130.50 | 55.91% |
| union | 176.74 | 110.45 | 37.51% |
| untyped | 169.70 | 106.67 | 37.14% |
| nullable | 149.41 | 107.16 | 28.28% |
| bool | 235.75 | 114.34 | 51.50% |
| stringify | 196.26 | 138.30 | 29.54% |
| object | 212.27 | 117.87 | 44.47% |
| variadic | 141.04 | 76.49 | 45.77% |
| keys | 141.62 | 76.43 | 46.04% |
| empty | 90.22 | 75.39 | 16.44% |
| request | 108.03 | 88.71 | 17.89% |
| shadowed | 70.68 | 63.06 | 10.78% |
| other class | 147.29 | 119.46 | 18.89% |
| controller | 4651.36 | 4148.22 | 10.82% |

The 18-request storefront sequence took 1.837 ms in PHP and 1.681 ms with the extension. With preload it took 1.803 ms and 1.709 ms respectively. The extension had a lower median in 27 of 31 paired rounds without preload and 28 of 31 with preload. These results include the earlier component changes.

## Controller selection

[ControllerResolver](../src/Symfony/Component/HttpKernel/Controller/ControllerResolver.php) reads the current `_controller` before invoking factories. The [native lookup](src/http_kernel.rs) borrows the request's ordinary ParameterBag only for this read. Both missing and null values are false in this branch. The Zend bridge copies a live value before returning to PHP. It reserves null for situations that require PHP access, including subclasses, lazy objects and observed execution.

A second lookup reads `_check_controller_is_allowed` when PHP reaches `checkController()`. A factory or container may have replaced the bag or changed the flag since the first read. PHP retains the callable checks, allowed types and attributes, function binding, autoloading, logging, protected factory methods and exceptions. The extension stores no controller or request between reads.

### Controller validation

Both [integration commands](#validation) run the 2,806 original HttpKernel tests, with 6,353 assertions and no skips. The [ten additional cases](tests/KernelControllerSelectionTest.php) cover a PSR-11 service that replaces the bag, a factory that enables checks, aliases, lazy requests, cyclic objects and virtual reads with the exact argument lists. The runner also calls the extension directly, changes the flag and verifies a fresh read.

A separate build that treated every controller as missing failed 129 original cases and nine new ones in each mode. The correct implementation also passed both suites on a debug build of PHP 8.5.14. One preloaded run of an earlier prototype lost a forked HttpCache child. All six full reruns with the reference, previous release and prototype passed with the default PCRE options and with PCRE JIT disabled. The cause remains unconfirmed. The validation commands keep the normal PHP settings.

Local comparisons covered 12,960 controller outcomes per CLI configuration and 51,840 per FPM configuration across the pinned sources, the PHP adapter and the extension. Each private FPM worker served 64 requests with and without preload in separate runs. CLI checks also covered disabled OPcache, tracing JIT and tracing JIT with preload. The comparisons included invocation results, object identity, exceptions, custom bag reads and reference changes. Cycles were collected in all cases.

### Controller measurements

```sh
python3 rust/tools/benchmark-json-controller.py --kernel-controllers --rounds 45 --iterations 57000
```

The [benchmark](benchmarks/kernel-controllers.php) uses PHP 8.5.6 on macOS arm64 with CLI OPcache. Each backend ran 45 rounds of 57,000 resolutions for each scenario. The last column counts paired rounds with a lower extension time. Construction and lookup are timed. Calls that verify the returned method run outside the timed loop.

| Controller | PHP ns | Extension ns | Time saved | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| missing | 57.90 | 50.76 | 12.33% | 40/45 |
| null | 64.38 | 50.58 | 21.44% | 43/45 |
| closure | 185.52 | 169.73 | 8.51% | 41/45 |
| flag false | 189.80 | 166.58 | 12.23% | 41/45 |
| invokable | 192.20 | 175.95 | 8.45% | 41/45 |
| pair | 241.69 | 223.20 | 7.65% | 38/45 |
| function | 179.46 | 166.06 | 7.47% | 42/45 |
| class | 320.45 | 312.48 | 2.49% | 34/45 |
| method | 535.21 | 529.51 | 1.06% | 32/45 |
| class pair | 304.47 | 291.44 | 4.28% | 38/45 |
| allowed | 311.60 | 288.21 | 7.51% | 41/45 |

In an earlier 31-round run concurrent with integration tests, the method case took 553.14 ns with the extension and 546.77 ns in PHP. After the integration tests, the extension led in 32 of 45 rounds. With all six listeners the median fell by 4.55% locally. All eight lifecycle and four JSON request cases had lower medians.

Twenty of 21 argument scenarios had lower extension medians across 37 rounds. The early variadic return took 50.05 ns compared with 49.82 ns in PHP. Both paths execute the same PHP guard. Moving that check behind the native call took 53.5 ns against 48.8 ns in an earlier trial. The native lookup therefore runs only after this guard.

The first concurrent storefront run saved 8.4% without preload and took 2.8% longer with preload. The second run measured 31 rounds of 54 sequences of 18 requests using the PHP container, Doctrine ORM, SQLite and Twig. Without preload the median went from 2.192 ms to 2.002 ms (23/31 faster rounds). With preload it went from 2.134 ms to 1.906 ms (22/31). These application results include all earlier component changes.

## Default values and sessions

The [default resolver](../src/Symfony/Component/HttpKernel/Controller/ArgumentResolver/DefaultValueResolver.php) consults a [Rust rule](src/http_kernel/defaults.rs) with three outcomes. A declared default wins, even when it is `false`, `0`, an empty array or `null`. Without a declaration, a typed nullable parameter receives `null` unless it is variadic. Other arguments stay unresolved. The [Zend adapter](src/http_kernel/attributes.rs) copies the value by the normal PHP rules, retaining object identity and references inside arrays.

The [session resolver](../src/Symfony/Component/HttpKernel/Controller/ArgumentResolver/SessionValueResolver.php) first calls `hasSession()`. PHP checks the requested class before Rust searches the current request attributes. This order matters when an autoloader changes the request. An attribute with the same name shadows the session even when its value is null. A ready session keeps its original identity and PHP performs the final `instanceof` check. PHP still invokes deferred factories, overridden methods and both virtual session reads in their original order.

The fast paths require ordinary, initialized objects with verified field layouts. Lazy metadata, custom bags, subclasses and execution observers keep the corresponding PHP calls. The extension stores no session, metadata or controller object across calls.

### Default and session validation

The two [integration commands](#validation) include all 2,806 original HttpKernel tests and [15 additional cases](tests/KernelOptionalArgumentsTest.php) with 26 assertions. The 61 lifecycle cases repeat these tests. The runner probes both extension entry points with an explicit zero, an implicit null, a shadowed session and an exposed session. Returning an empty result from both native functions in a separate build broke 16 original and eight supplemental tests, with and without preload. The normal implementation also passed both suites on a debug build of PHP 8.5.14.

The pinned source, PHP adapters and extension agreed on 23,104 local sequences per configuration. These varied attribute names, types, declared defaults, nullability, variadics, deferred factories, throwing factories and replacement sessions. CLI covered OPcache off, regular OPcache, preload, tracing JIT and tracing JIT with preload. Each private FPM worker served 64 requests of 361 sequences. The two FPM configurations used ordinary startup and preloading. The comparisons also verified identity and collection of cyclic default values.

### Default and session measurements

```sh
python3 rust/tools/benchmark-json-controller.py --kernel-optional-arguments --rounds 35 --iterations 43000
```

The [benchmark](benchmarks/kernel-optional-arguments.php) used PHP 8.5.6 on macOS arm64 with CLI OPcache. The first eight cases exercise default resolution. The remaining six exercise session resolution. Each backend ran 35 rounds of 43,000 calls per case. The last column counts paired rounds with a lower extension time.

| Scenario | PHP ns | Extension ns | Time saved | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| scalar | 83.64 | 61.29 | 26.73% | 30/35 |
| null | 84.11 | 61.37 | 27.04% | 30/35 |
| array | 83.91 | 61.35 | 26.88% | 29/35 |
| object | 87.69 | 63.11 | 28.03% | 30/35 |
| none | 80.63 | 41.31 | 48.77% | 33/35 |
| untyped | 65.43 | 41.32 | 36.85% | 31/35 |
| nullable | 96.70 | 63.28 | 34.56% | 27/35 |
| variadic | 93.91 | 41.26 | 56.06% | 32/35 |
| no session | 53.97 | 45.86 | 15.02% | 28/35 |
| ready | 213.40 | 141.96 | 33.48% | 30/35 |
| shadowed | 117.43 | 105.49 | 10.17% | 29/35 |
| other class | 89.62 | 87.22 | 2.68% | 24/35 |
| concrete | 238.36 | 152.87 | 35.87% | 31/35 |
| concrete shadow | 135.07 | 115.25 | 14.68% | 28/35 |

An earlier version inspected the session before PHP resolved the class. In an 11-round comparison with preload, that version took 173 ns for a concrete class with a shadowing attribute, compared with 131 ns in PHP. Checking the class first reduced the extension time to 119 ns in a separate trial. It also keeps mutations during autoload visible. All 21 earlier argument scenarios had lower medians in a separate 31-round comparison.

### Application and regression checks

The first 31-round storefront run used 54 sequences of 18 requests per round. Without preload the extension took 2.615 ms versus 2.362 ms in PHP, a 10.7% increase. With preload it took 2.781 ms versus 2.816 ms in PHP. After the other suites finished, the [storefront benchmark](tools/benchmark-cached-controller.py) ran 35 paired rounds of 126 sequences per backend. It checked the cache files, responses and database results. The application still uses Doctrine, SQLite, Twig and the PHP container.

| Trial | PHP ms | Extension ms | Faster rounds |
| --- | ---: | ---: | ---: |
| Warm | 2.115 | 1.903 | 27/35 |
| Preloaded | 2.584 | 2.460 | 24/35 |

All four JSON scenarios were faster in both local runs. The first controller comparison showed slower medians for a closure, an explicit false flag and a function. All eleven cases had lower medians in a 43-round repeat. The six-listener request improved by 5.02% on the second run. The four-listener request took 7.04% longer in that run. Both use a parameterless controller and return before the argument resolvers run.

The two earlier Linux HTTP regressions were faster locally. Three virtual matcher cases were slower in the local 48-case comparison. The first local run of the 57 alias and scheme cases improved all six earlier Linux regressions and had slower medians for two other scheme checks. A second run showed lower medians for 49 of 57 cases. The results varied under load. The component performance requirement remains open.

## Controller argument metadata

[ArgumentMetadataFactory](../src/Symfony/Component/HttpKernel/ControllerMetadata/ArgumentMetadataFactory.php) retains its static parameter cache. Without an explicit reflector, [Rust](src/http_kernel/metadata.rs) looks up a named callable using both the called class and the scope of the method. An inherited `Child::view` declared by `Base` uses `Child::view@Base`. A function such as `strlen` uses `::strlen@`. Keys are binary strings. Longer keys than the 384-byte stack buffer, dynamic calls handled by trampolines, misses and explicit reflectors follow the existing PHP lookup. Anonymous functions have no shared key. An ordinary anonymous function with parameters supplies its name directly, while a custom reflector keeps all its virtual calls.

Rust checks the complete list before construction. Each row must have exactly the seven fields produced by the factory, with no default expression or attributes. The [Zend bridge](src/zend_bridge.c) invokes the original constructor with eight arguments for each object. Binding a PHP object or string does not require persistent Rust ownership. A cold class lookup, a reference, a sparse list or observed execution can return control to the PHP loop. If any parameter has attributes or a default, PHP handles the whole list so that attribute clones and default expressions still run in order.

[Seven tests](tests/KernelArgumentFactoryTest.php) cover per-call identity, receiver collection, reflection, inheritance and evaluation order. The lifecycle runner also calls both native functions directly. A separate extension that returned an empty list for valid signatures produced 21 errors and 29 failures in the original HttpKernel suite and four errors and two failures in the new cases, both with and without preload. The 2,806 original HttpKernel tests and seven new cases passed under release PHP 8.5.6 and debug PHP 8.5.14.

The pinned source, the PHP adapter and the extension agreed on 4,608 local sequences per CLI configuration with OPcache off, regular OPcache, preload, tracing JIT and JIT with preload. Each run checked the exact anonymous class name before replacing that generated name in the comparison. Preloading changes the number PHP appends to the name. Private FPM workers agreed on 64 requests of 576 sequences per backend with and without preload. After warmup, 131,072 calls in each of the four release and debug configurations showed no increase in `memory_get_usage(false)`. This measures the Zend heap only.

### Metadata measurements

```sh
python3 rust/tools/benchmark-json-controller.py --kernel-metadata --rounds 35 --iterations 43000
```

The [benchmark](benchmarks/kernel-metadata.php) used PHP 8.5.6 on macOS arm64 with CLI OPcache. After warmup, each backend ran 35 rounds of 43,000 calls per signature. Each comparison checks the parameter names, equivalent values and fresh identities. The final column compares the extension with pinned PHP in a separate preloaded run of 25 rounds of 21,000 calls.

| Signature | PHP ns | Extension ns | Time saved | Faster rounds | Saved with preload |
| --- | ---: | ---: | ---: | ---: | ---: |
| zero | 403.81 | 160.52 | 60.25% | 35/35 | 58.39% |
| one | 788.66 | 447.26 | 43.29% | 34/35 | 43.44% |
| three | 1433.59 | 945.25 | 34.06% | 35/35 | 30.18% |
| six | 2388.39 | 1710.56 | 28.38% | 33/35 | 34.98% |
| variadic | 1976.50 | 1654.24 | 16.30% | 31/35 | 23.05% |
| invokable | 1104.28 | 696.89 | 36.89% | 34/35 | 37.08% |
| method | 1081.48 | 976.94 | 9.67% | 31/35 | 7.98% |
| function | 682.16 | 407.48 | 40.27% | 34/35 | 37.99% |
| named | 745.60 | 380.48 | 48.97% | 35/35 | 49.63% |
| closure | 1806.61 | 1579.52 | 12.57% | 30/35 | 10.93% |
| empty closure | 285.49 | 160.38 | 43.82% | 35/35 | 47.91% |
| defaults | 1145.06 | 888.52 | 22.40% | 30/35 | 20.50% |
| attribute | 1212.21 | 899.72 | 25.78% | 34/35 | 24.19% |
| mixed | 1554.90 | 1324.00 | 14.85% | 33/35 | 12.49% |

An earlier prototype took 1,387 ns for an anonymous function with parameters versus 1,340 ns in PHP with preload. Passing its name directly to the parameter reader avoided a second check. In the preloaded comparison above, 13 of 14 scenarios also improved on the previous extension. The empty anonymous function took 161.0 ns versus 148.4 ns previously and 309.1 ns in pinned PHP. At this point the empty closure still needed a reflector when the caller supplied none.

### Storefront and earlier scenarios

The [cached storefront](tools/benchmark-cached-controller.py) still runs Doctrine, SQLite, Twig and the PHP container. Each sequence comprises 18 requests. All runs produced the same responses, database changes and cache files. The first comparison overlapped other tests and builds. The second used more sequences per round. The figures are milliseconds per sequence.

| Preload | Rounds | Sequences per round | PHP ms | Extension ms | Faster rounds |
| --- | ---: | ---: | ---: | ---: | ---: |
| Off | 31 | 54 | 2.942 | 2.726 | 21/31 |
| On | 31 | 54 | 2.559 | 2.793 | 16/31 |
| Off | 35 | 126 | 2.167 | 1.973 | 27/35 |
| On | 35 | 126 | 2.096 | 1.972 | 26/35 |

All eleven controller and four JSON cases had lower extension medians. The variadic guard in the attribute resolver was 0.20% slower on the first run. It returns before the native call. All 21 argument scenarios had lower medians in a 35-round repeat. The four Linux scheme regressions were faster locally. The first repeat found a slower HTTP scheme check, then all 31 cases improved in a 29-round comparison.

The first default and session run had a slower median for a concrete class with a shadowing attribute. The second run improved that case and found a slower median for an unrelated class, which returns before the native call. All 14 cases had lower extension medians in a separate run of 41 rounds of 73,000 calls.

All eight kernel cases had lower medians over 25 rounds. The six-listener request was 0.67% slower in a 31-round repeat. The dispatcher currently checks the propagation method again on each change of event class. The cross-platform performance requirement remains open.

## Alternating events and empty closures

A controller request can dispatch six distinct kernel events. Keeping the last class alone required inspecting the propagation method at every transition. The [dispatcher](EVENT_DISPATCHER.md#cached-dispatch) now keeps eight class entries in the Zend adapter. This holds all six classes plus view and exception events. The cache stays local to the PHP request and never stores event objects or listeners.

The adapter can also recognize an empty anonymous user function before constructing a reflector. Zend reports the variadic tail separately from the positional count. The adapter checks both, ignores trampolines and leaves an explicit reflector in charge. A named zero-argument function still follows the cache rules in the [factory](../src/Symfony/Component/HttpKernel/ControllerMetadata/ArgumentMetadataFactory.php).

The [anonymous controller cases](tests/KernelAnonymousArgumentsTest.php) cover a variadic-only closure, an optional parameter and an explicit reflector for a different signature. The [reuse](tests/KernelEventReuseTest.php) and [eviction](tests/KernelPropagationTest.php) cases cover both sides of the eight-class limit.

Removing the variadic check in an isolated extension caused the original `testVariadicRateLimitsAreLeftToOtherResolvers` and the new variadic-only closure test to fail, both with and without preload. All seven additional cases passed under PHP 8.5.6 and debug PHP 8.5.14. Both configurations also passed all 288 original EventDispatcher and 2,806 original HttpKernel cases.

The pinned source, PHP adapter and extension agreed on 23,104 event sequences and 4,608 controller signatures per CLI mode, including tracing JIT and preload together. Each FPM worker served 64 requests for each comparison, with 23,104 event sequences and 36,864 metadata sequences in total per backend and mode. Cache and exception replay checks passed 4,096 iterations each under tracing JIT with and without preload.

### Propagation and closure measurements

Local comparisons on macOS arm64 used PHP 8.5.6 with CLI OPcache. The order of pinned PHP, the previous extension (`2fa0c4d544`) and the candidate rotated each round. The [event benchmark](benchmarks/kernel-events.php) ran 25 rounds of 9,100 requests per scenario. The `observed` scenario has four listeners and `all` has six. All eight scenarios took less time than pinned PHP with preload on and off. Four scenarios in each mode took longer than the previous extension, including the early return and exception scenarios in both modes.

The [metadata comparison](benchmarks/kernel-metadata.php) ran 33 rounds of 23,000 calls with preload. All fourteen scenarios took less time than pinned PHP. The six-parameter, variadic and invokable cases were up to 2.2% slower than the previous extension. An earlier 19-round comparison during concurrent builds had slower variadic and default cases than pinned PHP.

| Scenario | Preload | PHP ns | Previous ns | Candidate ns | Saved vs PHP | Saved vs previous |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| observed | Off | 3693.26 | 3584.27 | 3307.06 | 10.46% | 7.73% |
| all | Off | 3887.13 | 3844.60 | 3623.61 | 6.78% | 5.75% |
| observed | On | 4207.39 | 3785.88 | 3748.22 | 10.91% | 0.99% |
| all | On | 4549.74 | 4515.30 | 4049.50 | 10.99% | 10.32% |
| empty closure | On | 233.38 | 134.40 | 56.20 | 75.92% | 58.19% |

The working tree release build also had lower medians than pinned PHP for all 23 dispatch, eight kernel, fourteen metadata and four JSON cases in separate runs. The 35-round kernel comparison measured 19.41% less time with four listeners and 8.73% less with six.

The storefront used the PHP container, Doctrine, SQLite and Twig. Each backend ran 31 rounds of 54 sequences of 18 requests, checking cache files, database results and response content. Without preload, the median fell from 3.772 ms to 3.189 ms with lower times in 20 of 31 rounds. With preload it fell from 2.264 ms to 2.169 ms with lower times in 23 rounds. Other tests ran concurrently, so compare timings within each trial.

The local HTTP repeat covered the three slower cases on Linux, which all had lower extension medians locally. Five other cases were slower in 25 rounds, namely `fixed sibling`, `virtual expression`, `bodyNoArray`, `bodySyntaxPayload` and `bodyScalar`. A second run of 27 rounds found lower medians in 57 of 60 cases. The slower cases were `alternating hosts`, `missing`, `virtual attribute`. The cross-platform performance requirement remains open.

Both slower Linux scheme checks improved locally. The 19-round comparison improved 27 of 31 cases. It found slower medians for `scheme check hit`, `scheme trace http 1`, `scheme trace https 0` and `scheme trace wss 1`. The 25-round argument comparison improved 20 of 21 cases. The slower medians concerned `missing`.

## Named controller arguments

[ControllerArgumentsEvent](../src/Symfony/Component/HttpKernel/Event/ControllerArgumentsEvent.php) reads the original argument list before consulting the controller reflector. The event keeps its existing cache and invalidates it on replacement of the controller or its arguments. The extension takes the current signature on every cache miss. A listener can reinitialize the same reflector between reads.

[The Rust mapper](src/http_kernel/named.rs) uses integer positions for fixed parameters. An [explicit null](src/http_kernel/binding.rs) wins over a default. A missing required position is omitted until the listener supplies a value. Fixed arguments are copied by value. For a variadic tail the offset counts entries in insertion order, including string keys. Only integer keys are renumbered. A reference with another owner stays shared and a reference whose bucket is its sole owner becomes an independent value. The new array starts at its first entry.

The Zend adapter reads a closure's live signature or resolves the declaring class and name of a built-in method reflector without autoloading. It accepts a literal default only at the corresponding receive instruction. PHP handles expressions, unavailable internal defaults, custom reflectors and unrecognized layouts. No PHP callback runs while Rust borrows a descriptor. All argument values remain visible to Zend.

### Named argument validation

The [additional tests](tests/KernelNamedArgumentsTest.php) passed on pinned PHP and on both extension revisions. They cover references, holes, binary keys, metadata, defaults that throw or replace arguments, cache invalidation and collection of cyclic objects. The integration runner also calls the extension directly so that returning the PHP fallback on every signature fails the gate.

A separate comparison used 23,104 sequences per configuration, with four snapshots per sequence. Each read included a second cache access and reference mutation. Pinned PHP, the working tree without the extension and the release extension agreed in CLI with OPcache off, on, preloaded and with the tracing JIT both with and without preload. Private FPM matched the same cases across 64 requests in one worker for each backend and preload setting. Each worker also passed 128 checks of object lifetime.

The complete HttpKernel suite passed 2,806 tests and 6,353 assertions on each backend. The additional lifecycle run passed 81 tests and 276 assertions. The same 13 new tests and both complete HttpKernel and EventDispatcher suites also passed under debug PHP 8.5.14, with and without preloading. An isolated extension returning an empty map for every supported nonempty signature caused 15 errors and 15 assertion failures in the original suite and three errors and eight assertion failures in the new tests in both configurations. The negative control changed only the isolated adapter.

All 125 Rust tests, formatting, Clippy, rustdoc, dependency checks and the 87 Python checks passed. The full boundary run covered 4,174 tests and 44,257 assertions per backend. The PHP controller pilot with Doctrine, SQLite and Twig matched all four cache phases with and without preload. All 8,825 protected upstream files stayed unchanged.

On the loaded macOS machine the PHP server used by three unchanged HttpFoundation fixture groups needed 1.49 seconds to start with all three database drivers. The tests wait one second. The first PHP run had 25 connection failures. Passing all three drivers directly to PHPUnit restored the server tests but lost two Redis tests in separate processes. The subsequent run passed Memcached and MongoDB to PHPUnit as CLI options. All child processes inherited Redis and the selected Symfony extension setting. This retained both Redis tests and the original skip inventory. When the loaded machine again exceeded the start time, the complete native suite was repeated separately using the same drivers. The comparison includes all cases in the 155 suites. No global PHP configuration, test or timeout changed.

### Named argument measurements

Run the [benchmark](benchmarks/kernel-named-arguments.php) from the repository root with the release extension.

```sh
python3 rust/tools/benchmark-json-controller.py --kernel-named-arguments --rounds 31 --iterations 29000 --report-only --json /tmp/kernel-named-arguments.json
```

Each round used 29,000 reads per case with PHP 8.5.6 on macOS ARM64. Each iteration replaces the event arguments before reading their names, except for `cached` which reads the same result repeatedly. The benchmark checks the values on the first and last reads and requires distinct default objects after invalidation. The table shows median elapsed nanoseconds and the number of paired rounds with a lower extension time. Other validation tasks ran concurrently.

| Case | PHP ns | Extension ns | Time saved | Lower time out of 31 |
| --- | ---: | ---: | ---: | ---: |
| zero | 467.29 | 506.11 | -8.31% | 12 |
| one | 969.73 | 716.58 | 26.11% | 25 |
| three | 1593.31 | 902.93 | 43.33% | 30 |
| method | 906.92 | 722.59 | 20.33% | 24 |
| inherited | 1527.49 | 932.08 | 38.98% | 28 |
| static | 1413.31 | 925.72 | 34.50% | 30 |
| invokable | 866.17 | 719.58 | 16.92% | 26 |
| first class | 1015.80 | 644.98 | 36.51% | 26 |
| variadic | 1317.70 | 756.67 | 42.58% | 29 |
| empty tail | 1227.46 | 834.21 | 32.04% | 27 |
| references | 1398.27 | 921.82 | 34.07% | 27 |
| defaults | 1523.45 | 915.91 | 39.88% | 29 |
| supplied | 1228.16 | 786.16 | 35.99% | 26 |
| object default | 1191.19 | 1325.75 | -11.30% | 12 |
| sparse | 1704.91 | 751.42 | 55.93% | 28 |
| keyed tail | 1478.74 | 1031.05 | 30.28% | 25 |
| internal | 1018.88 | 779.70 | 23.47% | 22 |
| cached | 140.94 | 120.11 | 14.77% | 17 |

An independent check used process user CPU time to reduce the effect of scheduling delays. It rotated pinned PHP, the preceding extension at `d155aa9ab5` and the candidate over 15 rounds of 21,500 reads. Each setting used the corresponding controller event source. In the first prototype a variadic tail could retain a reference after its last external owner was removed. The [additional regression test](tests/KernelNamedArgumentsTest.php) failed on that prototype and passes with the corrected reference count check. Reading the original mixed buckets directly also avoids conversion of string keys.

| Case | Preload | PHP ns | Previous ns | Extension ns | Time saved vs PHP |
| --- | --- | ---: | ---: | ---: | ---: |
| zero | Off | 285.91 | 286.05 | 295.81 | -3.47% |
| one | Off | 573.16 | 568.93 | 430.05 | 24.97% |
| three | Off | 952.51 | 949.21 | 499.49 | 47.56% |
| defaults | Off | 916.05 | 921.35 | 519.81 | 43.25% |
| object default | Off | 739.02 | 735.86 | 731.02 | 1.08% |
| sparse | Off | 966.60 | 973.16 | 460.37 | 52.37% |
| keyed tail | Off | 860.98 | 860.00 | 620.79 | 27.90% |
| internal | Off | 615.30 | 612.00 | 485.86 | 21.04% |
| cached | Off | 88.79 | 88.42 | 87.40 | 1.57% |
| zero | On | 288.19 | 286.37 | 301.53 | -4.63% |
| one | On | 572.05 | 565.44 | 438.09 | 23.42% |
| three | On | 950.60 | 950.56 | 491.16 | 48.33% |
| defaults | On | 911.86 | 922.09 | 522.84 | 42.66% |
| object default | On | 734.74 | 738.74 | 730.00 | 0.65% |
| sparse | On | 975.16 | 976.56 | 457.91 | 53.04% |
| keyed tail | On | 858.93 | 856.47 | 617.12 | 28.15% |
| internal | On | 619.67 | 609.12 | 492.65 | 20.50% |
| cached | On | 87.91 | 87.40 | 90.37 | -2.80% |

The final PHP branch avoids two temporary variables on each cache miss. For an empty argument list and an exact function reflector it returns an empty result directly for zero parameters and reads a single default once through PHP. The first implementation of this shortcut took 11.94% more CPU time than pinned PHP for an empty signature without preload. The final implementation reduced that difference to 3.47%. The remaining difference with preload was 4.63%. Cached reads took 1.57% less CPU time without preload and 2.80% more with preload. The chosen variant keeps the private cache uninitialized until the first read and unsets it on invalidation.

### Application and regression checks

The [kernel](benchmarks/kernel-events.php), [metadata](benchmarks/kernel-metadata.php), [dispatch](EVENT_DISPATCHER.md) and JSON checks had lower extension medians in all 8, 14, 23 and 4 cases respectively. The earlier resolver comparison showed lower medians in 19 of 21 cases. Skipping a variadic argument and the shadowed request took longer. The four-parameter controller took 18.56% less time. The empty signature and object default took longer in the 31-round named argument comparison. The other 16 cases improved. The three-argument closure and variadic case used 43.33% and 42.58% less time respectively.

The 25-round resolver repeat showed lower extension medians in 20 of 21 cases. Only `missing` took longer.

The 25-round named argument repeat showed lower extension medians in 17 of 18 cases. Only `zero` took longer.

The 27-round HTTP repeat showed lower extension medians in 52 of 55 cases. The slower cases were `bodyNoArray`, `missing` and `stack main`. The submitted form, previously slower on Linux, took 498.17 ns with pinned PHP and 495.60 ns with the extension locally.

The 15-round HTTP repeat showed lower extension medians in 54 of 55 cases. Only `virtual expression` took longer. All three slower cases from the first HTTP comparison improved in this run. The submitted form took 334.93 ns with pinned PHP and 283.35 ns with the extension.

Each storefront run used the PHP container, Doctrine, SQLite and Twig for 31 rounds of 54 sequences of 18 requests. Without preload, the median was 5.586 ms with pinned PHP and 5.357 ms with the extension, which took less time in 17 of 31 rounds. With preload, the median was 6.088 ms with pinned PHP and 6.299 ms with the extension, which took less time in 16 of 31 rounds. The preloaded extension won a small majority of paired rounds and had a higher overall median. The storefront checks the full request path and does not isolate a call to getNamedArguments(). The cross-platform performance requirement remains open.

## Controller resolver chain

The [argument resolver](../src/Symfony/Component/HttpKernel/Controller/ArgumentResolver.php) invokes the metadata factory once. With the standard attribute resolver first in a packed list and no named resolver container, [Rust](src/http_kernel/attributes.rs) can read consecutive arguments directly. A request can be injected only if the next resolver is the standard request resolver and the type matches exactly. A present null still shadows the request.

The [selection rule](src/http_kernel/chain.rs) can stop in three ways. A complete list returns immediately. A shorter list records that the next argument missed the attribute resolver or was variadic. PHP skips just that resolver for that argument and starts at the beginning for subsequent arguments. When a conversion needs user code or diagnostics, Rust drops the partial list and PHP processes the full signature. A resolver that changes the request can therefore influence later arguments. Named and disabled resolvers, decorators, iterators, custom bags, metadata overrides and lazy objects keep their PHP behavior. No PHP callback runs while Rust borrows the request or parameter table.

For an anonymous closure with required untyped parameters, [metadata creation](src/http_kernel/metadata.rs) copies the parameter names and the closure name from the live signature. PHP still constructs fresh ArgumentMetadata objects. Typed, variadic, attributed and defaulted parameters follow the existing reflector path. A first miss reuses Zend's immutable empty array. A nonempty result is always a new PHP array.

The private Cargo package 0.0.16 and the extension share the exact selection module. The standalone example supplies lookup, conversion and request callbacks, demonstrating where an application must take over. Its workspace passed 127 tests in both profiles and ran all 17 examples offline. A separate application used the extracted source package without loading PHP. Of the 21 modules, 18 are identical to extension source files. This is a local experiment. Composer still supplies the Symfony classes, Doctrine and Twig.

### FrameworkBundle arguments

FrameworkBundle passes a lazy list of resolvers and a container of named ones. The path above never applied there. For a `RewindableGenerator`, [Rust](src/http_kernel/leading.rs) now reads the list once per `ArgumentResolver`, up to the request attribute resolver. Every earlier resolver must be a known Symfony class: request, session, UID, backed enum, date, Doctrine entity, current user or security token. An application resolver or a debug decorator placed before the attributes keeps the whole chain in PHP.

Reading the list creates the resolver services. Rust therefore waits for a parameter that makes the PHP chain visit the same resolvers. An earlier read created the Doctrine registry one request too soon, so Symfony cleared the entity manager before the next request.

Those resolvers all decline untyped parameters and the `int`, `string`, `bool` and `float` types. Rust reads these directly from the attributes, along with the exact request class. A parameter with a PHP attribute, any other type, or a value that needs a diagnostic follows the PHP chain. After a partial result, PHP starts again with the first resolver for the next parameter.

One side effect disappears. The original resolvers pass names such as `int` to `is_subclass_of()`, which calls the autoloaders on each request.

The [added tests](tests/KernelFrameworkArgumentsTest.php) cover priorities, pinned and disabled resolvers, partial results, conversions and a failing service. A local comparison of 300,000 random calls returned the same values and exceptions as the complete chain. Around 14,500 of them used the direct path. The others exercised the return to PHP.

On PHP 8.5.6 and macOS arm64, a FrameworkBundle controller with a request and an integer took 25.4 to 27.4 µs per handled request, down from 28.8 to 30.3 µs. Behind the [application server](server/README.md) with ten busy workers, PHP used about 7% less CPU time per request in four of four paired rounds. Throughput did not change measurably.

### Resolver chain validation

The [nine new tests](tests/KernelResolverChainTest.php) cover the first miss, request identity, mutation during conversion, custom metadata, decorated and disabled resolvers, generator cleanup, default construction, references and garbage collection. The [integration runner](tools/test-event-dispatcher-integrations.py) separately checks the native entry points. It verifies successful resolution, partial results and cases that must run in PHP.

The original 2,806 HttpKernel cases and 6,353 assertions passed on PHP and the extension with and without preload. The PHP 8.5.14 debug build also passed both modes. The lifecycle suite contains 90 cases and 322 assertions. It repeats the new checks from the 4,183 boundary cases. All 8,825 protected upstream files were unchanged.

A local replay compared results, warnings, exceptions and resolver calls across pinned PHP, the PHP adapter and the extension. Each CLI configuration covered 23,104 sequences of four calls with OPcache disabled, enabled, preloaded, tracing JIT and preloaded tracing JIT. Each FPM configuration used one worker for 64 requests of 361 sequences and 128 collection checks, with and without preload. An isolated build replacing native arguments with false caused failures in both the original and additional tests in both modes.

### Resolver chain measurements

Run the [comparison](benchmarks/kernel-resolver-chain.php) from the repository root after building the release extension.

```sh
python3 rust/tools/benchmark-json-controller.py --kernel-resolver-chain --rounds 25 --iterations 6200
```

The table reports median elapsed nanoseconds for 25 alternating rounds of 6,200 calls on macOS arm64 with PHP 8.5.6 and CLI OPcache. The reference is the commit in [baseline.json](baseline.json). A win means the extension took less time within the same round. The extension median was lower in 18 of 19 cases. Slower medians occurred for `custom fallback`.

| Controller or resolver | PHP ns | Extension ns | Time saved | Wins out of 25 |
| --- | ---: | ---: | ---: | ---: |
| zero | 931.24 | 374.33 | 59.80% | 25 |
| one | 3376.26 | 1693.25 | 49.85% | 25 |
| int | 4054.59 | 2874.28 | 29.11% | 25 |
| three | 7802.53 | 3777.31 | 51.59% | 25 |
| typed | 9964.72 | 6092.09 | 38.86% | 25 |
| four | 12430.77 | 7856.89 | 36.79% | 25 |
| nullable | 3609.17 | 2920.39 | 19.08% | 25 |
| method | 6120.34 | 2918.35 | 52.32% | 25 |
| invokable | 7353.18 | 2851.09 | 61.23% | 25 |
| cache | 7047.40 | 2906.55 | 58.76% | 24 |
| request | 4428.92 | 2859.83 | 35.43% | 25 |
| default | 5678.12 | 5177.43 | 8.82% | 17 |
| partial | 11637.86 | 9194.28 | 21.00% | 25 |
| variadic | 5224.67 | 4350.98 | 16.72% | 24 |
| with tail | 7140.97 | 6082.78 | 14.82% | 23 |
| custom first | 3190.03 | 2321.03 | 27.24% | 23 |
| custom next | 3431.69 | 1898.41 | 44.68% | 25 |
| custom fallback | 4043.17 | 4072.19 | -0.72% | 16 |
| named key | 3963.64 | 3464.17 | 12.60% | 19 |

A second comparison measured user CPU time in 15 rotating rounds of 5,500 calls per case. It used the corresponding resolver source for each of pinned PHP, the preceding extension at `71d137f360` and the candidate. The earlier prototype restarted the PHP loop at the first parameter after any miss. Resuming at the first unhandled resolver avoids repeated lookups. Before the empty-array change, the preloaded custom fallback took 5.41% more CPU time than pinned PHP in one run.

| Case | Preload | PHP ns | Previous ns | Extension ns | Time saved vs PHP |
| --- | --- | ---: | ---: | ---: | ---: |
| zero | Off | 820.00 | 344.91 | 347.45 | 57.63% |
| typed | Off | 8523.09 | 6672.18 | 5294.36 | 37.88% |
| request | Off | 3570.73 | 3248.73 | 2525.27 | 29.28% |
| default | Off | 4993.64 | 4698.00 | 4712.00 | 5.64% |
| partial | Off | 10235.27 | 8885.27 | 7612.18 | 25.63% |
| variadic | Off | 4504.55 | 3733.64 | 3709.64 | 17.65% |
| custom first | Off | 2784.00 | 2595.45 | 1904.36 | 31.60% |
| custom fallback | Off | 3593.27 | 3521.27 | 3490.73 | 2.85% |
| named key | Off | 3514.55 | 2784.00 | 3000.36 | 14.63% |
| zero | On | 795.64 | 293.82 | 293.82 | 63.07% |
| typed | On | 8318.00 | 6613.82 | 5205.09 | 37.42% |
| request | On | 3450.55 | 3264.00 | 2454.73 | 28.86% |
| default | On | 4743.64 | 4361.82 | 4461.82 | 5.94% |
| partial | On | 9876.18 | 8720.36 | 7471.27 | 24.35% |
| variadic | On | 4184.00 | 3741.27 | 3710.00 | 11.33% |
| custom first | On | 2709.82 | 2533.64 | 1955.82 | 27.82% |
| custom fallback | On | 3423.64 | 3489.82 | 3275.45 | 4.33% |
| named key | On | 3429.09 | 2782.55 | 2677.64 | 21.91% |

Without preload, 19 of 19 extension medians were lower than pinned PHP and 16 were lower than the preceding extension. The previous extension was faster for `zero`, `default` and `named key`.

With preload, 19 of 19 extension medians were lower than pinned PHP and 17 were lower than the preceding extension. The previous extension was faster for `zero` and `default`.

The first comparison ran alongside validation work. The custom fallback took 0.72% longer by overall median even though it finished sooner in 16 of 25 paired rounds. A separate 37-round repeat with 9,700 calls per case showed lower extension medians in all 19 cases. The custom fallback took 1662.71 ns in PHP and 1508.58 ns in the extension, a 9.27% reduction with 34 wins. The typed controller and partial resolution took 37.42% and 26.03% less time. These measurements compare the complete extension to pinned PHP and include earlier changes to metadata creation.

### Other workloads

| Workload | Lower medians vs PHP | Cases without a lower median |
| --- | ---: | --- |
| Kernel | 8/8 | None |
| Individual resolvers and combined controller | 21/21 | None |
| Controller selection | 11/11 | None |
| Named controller arguments | 15/18 | `zero`, `object default` and `cached` |
| Metadata | 14/14 | None |
| Defaults and sessions | 14/14 | None |
| Event dispatch | 23/23 | None |
| JSON controller | 4/4 | None |

Without preload, the cached storefront took 1.519 ms with pinned PHP and 1.369 ms with the extension per sequence of 18 requests. The extension took less time in 29 of 31 rounds. With preload, the cached storefront took 1.589 ms with pinned PHP and 1.461 ms with the extension per sequence of 18 requests. The extension took less time in 28 of 31 rounds. Each round ran 54 sequences with the PHP container, Doctrine ORM, SQLite and Twig. The timings cover full requests. They do not isolate the resolver. The cross-platform performance target remains open.

In a separate 25-round repeat of the named argument comparison, 16 of 18 extension medians were lower. The object default improved. The empty signature took 4.93% more time and the cached read took 2.04% more time. Both are tracked separately from the controller resolver chain.

## Exception response status

When an exception listener supplies a response, [HttpKernel](../src/Symfony/Component/HttpKernel/HttpKernel.php) asks first whether that listener allows a custom code. If so, even a lazy response stays untouched by the check. Otherwise [Rust](src/http_status.rs) preserves 400 through 599 and the response redirect codes 201, 301, 302, 303, 307 and 308. Codes such as 204, 300 and 304 require replacement. PHP uses the current throwable to apply the HTTP exception's status and headers or the default 500, then filters the response as before.

The first version only recognized Response itself. The [Zend bridge](src/zend_bridge.c) also recognizes JsonResponse and other children inheriting all three predicates and the original status property. It remembers one verified child class until the next request and reads the actual status each time. With an override, a property hook, a lazy object, an observer or a custom execution handler, PHP calls isClientError, isServerError and isRedirect in order and stops as soon as one returns true. PHP retains controller invocation, virtual setters, response listeners, streaming and stack cleanup.

HttpFoundation and HttpKernel share the same redirect rule. A separate private Cargo example at 0.0.17 uses the same source file. Its workspace passed 132 tests in debug and release builds and ran all 18 examples offline. The standalone consumer also ran against the extracted crate.

### Exception response validation

The [status tests](tests/KernelExceptionStatusTest.php) exercise every code from 100 through 599, custom codes, replacement exceptions, headers and virtual calls. The [lifecycle tests](tests/KernelExceptionLifecycleTest.php) cover alternating subclasses, lazy responses, listener replacement and parent request restoration after a predicate or stream throws. All nine cases and 1,582 assertions passed on pinned PHP, the preceding extension and the candidate. A separate build with the decision inverted failed ten original cases and seven new ones, both with and without preload.

The complete 2,806 original HttpKernel tests passed with 6,353 assertions on both backends with and without preload, including a PHP 8.5.14 debug build. The lifecycle suite passed 99 tests and 1,904 assertions. The unchanged HttpFoundation suite matched on 2,425 tests, 4,657 assertions and 14 existing skips. EventDispatcher, Routing and DependencyInjection matched on 288, 1,709 and 2,247 tests respectively, including ten existing DI skips. All 8,825 protected files stayed unchanged.

A local replay compared results and listener order for 23,104 sequences of four calls per mode on pinned PHP, the PHP adapter and the extension. It included overridden predicates, property hooks, listener exceptions, response replacement, status mutations and child requests. CLI results agreed with OPcache off, on, preloaded, tracing JIT and tracing JIT with preload. A private FPM worker per backend processed 64 requests of 361 sequences with 128 collection checks per configuration. Results agreed both with and without preload.

### Exception response measurements

On macOS arm64 with PHP 8.5.6, the [comparison](benchmarks/kernel-exception-status.php) runs complete handled requests with a reused response. It checks status, response identity, stack restoration and headers. The [runner](tools/benchmark-json-controller.py) accepts `--kernel-exception-status`. The table shows wall time medians from 27 alternating rounds of 4,100 requests per case. The extension includes the earlier HTTP and kernel changes.

| Case | Pinned PHP ns | Extension ns | Time saved | Faster rounds |
| --- | ---: | ---: | ---: | ---: |
| ok | 6835.59 | 4589.39 | 32.86% | 27 |
| created | 6613.14 | 4634.53 | 29.92% | 24 |
| empty | 6713.52 | 4688.13 | 30.17% | 24 |
| multiple | 6866.83 | 4661.34 | 32.12% | 26 |
| redirect | 6587.85 | 4602.80 | 30.13% | 26 |
| not modified | 6864.97 | 4738.70 | 30.97% | 26 |
| temporary | 6563.49 | 4679.24 | 28.71% | 27 |
| permanent | 6497.91 | 4609.03 | 29.07% | 27 |
| client | 6437.60 | 4622.43 | 28.20% | 26 |
| server | 6476.94 | 4679.71 | 27.75% | 26 |
| http | 7506.78 | 5915.39 | 21.20% | 25 |
| http redirect | 6509.64 | 4480.21 | 31.18% | 26 |
| replaced | 7661.65 | 5908.96 | 22.88% | 26 |
| allowed | 6416.05 | 4547.24 | 29.13% | 26 |
| json | 6914.63 | 4724.25 | 31.68% | 27 |
| subrequest | 6838.20 | 4782.84 | 30.06% | 26 |

To isolate the new rule, a second comparison rotated pinned PHP, the preceding extension at `0e5617836c` and the candidate over 15 rounds of 3,000 requests. The following medians use process user CPU time. The custom code case bypasses the new rule and serves as a control.

| Case | Preload | PHP ns | Previous ns | Extension ns | Time saved vs previous |
| --- | --- | ---: | ---: | ---: | ---: |
| ok | Off | 5123.00 | 3670.33 | 3594.00 | 2.08% |
| created | Off | 4852.67 | 3597.33 | 3495.33 | 2.84% |
| client | Off | 4768.67 | 3523.67 | 3497.00 | 0.76% |
| http | Off | 5591.33 | 4454.67 | 4403.67 | 1.14% |
| allowed | Off | 4803.00 | 3510.67 | 3478.00 | 0.93% |
| json | Off | 5132.33 | 3674.33 | 3614.00 | 1.64% |
| subrequest | Off | 5124.00 | 3664.33 | 3596.00 | 1.86% |
| ok | On | 4566.67 | 3400.33 | 3334.33 | 1.94% |
| created | On | 4332.67 | 3181.00 | 3031.00 | 4.72% |
| client | On | 4260.67 | 3189.00 | 3195.00 | -0.19% |
| http | On | 5057.00 | 4204.67 | 4118.00 | 2.06% |
| allowed | On | 4276.67 | 3157.67 | 3182.67 | -0.79% |
| json | On | 4573.33 | 3497.67 | 3376.33 | 3.47% |
| subrequest | On | 4555.33 | 3484.00 | 3355.67 | 3.68% |

All 16 cases took less CPU time than pinned PHP in both settings. Against the preceding extension, all 16 improved without preload and 14 improved with preload. With preload the client error and custom code took 0.19% and 0.79% longer respectively.

The other comparisons showed lower extension medians in all 8 kernel, 19 resolver chain, 21 argument, 4 JSON, 23 dispatch and 120 HTTP cases. In a separate 27-round check of response status and request body, all 72 improved. This includes the two slower HTTP cases from the previous Linux run, a referenced status and a submitted form.

The first named argument run showed lower extension medians in 16 of 18 cases. The empty signature and object default took longer. Over 37 more rounds the object default improved but the empty signature and cached read took 5.36% and 2.30% longer. Five local alternatives tested earlier reflection and a separate method on a cache miss. The latter reduced cached reads from 30.43 to 25.46 ns of user CPU time without preload but increased empty signatures from 101.62 to 120.76 ns and slowed every measured miss. Reading parameters early also slowed default resolution. Both changes were discarded.

A controller method without parameters now returns before the call to the extension, and Zend finds the names of a `ReflectionMethod` without two lookups. It took 1,868 instructions, against 1,533 in PHP, and now takes 1,623. Methods with parameters took 6% less time. An empty closure still takes 2 to 4 ns more than in PHP. Three other orders of the checks moved this cost to the other cases, so they were discarded.

Without preload, the cached storefront took 1.458 ms on pinned PHP and 1.308 ms with the extension per sequence of 18 requests, a 10.33% reduction. The extension took less time in 31 of 31 rounds.

With preload, the cached storefront took 1.471 ms on pinned PHP and 1.345 ms with the extension per sequence of 18 requests, an 8.59% reduction. The extension took less time in 31 of 31 rounds.

Each round used 54 sequences with the PHP container, Doctrine ORM, SQLite and Twig. The application also passed cache generation, reuse, invalidation and reuse after rebuilding across four backend sequences in both preload settings. These are whole application measurements. The individual status decision accounts for only part of the kernel work.

## Named arguments of an empty signature

`ControllerArgumentsEvent::getNamedArguments()` counts the parameters before looking at the kind of reflector. An empty signature without arguments takes 2,897 instructions, against 2,952 before and 2,868 in PHP.

## HTTP cache variants

[Store](../src/Symfony/Component/HttpKernel/HttpCache/Store.php) keeps every variant of a page in one serialized list. [Rust](src/http_kernel/cache_store.rs) reads this list without building PHP arrays, applies the `Vary` header of each entry and returns only the matching entry for PHP to restore. It reads the whole list, so damaged metadata stays a miss. Numeric names, null `Vary` lines and any other format go to the PHP loop. A child of `HeaderBag` also uses this loop, because PHP reads its headers once for each entry.

The [added tests](tests/HttpCacheEntriesTest.php) run on both backends. A local comparison of 600,000 random lists, some of them damaged, found no difference in the 208,000 cases that Rust decided.

A fresh page of 4 KB served by `HttpCache` took these minimum times on an Apple silicon machine, in microseconds. "Before" is the extension without this change and without the [direct header writes](HTTP_FOUNDATION.md#direct-header-writes), which account for most of the first line.

| Page | PHP | Before | Now |
| --- | ---: | ---: | ---: |
| No `Vary` | 57.8 | 80.3 | 56.4 |
| 12 variants, newest | 71.8 | 97.3 | 65.8 |
| 12 variants, oldest | 77.1 | 102.6 | 67.9 |

Reading the two files takes about 60% of the first line. A native read was tested and discarded: it saved about 1 µs for small files and was slower than PHP from 400 KB.

## ESI and SSI tags

[Esi](../src/Symfony/Component/HttpKernel/HttpCache/Esi.php) and [Ssi](../src/Symfony/Component/HttpKernel/HttpCache/Ssi.php) pass the page to [Rust](src/http_kernel/surrogate.rs), which replaces the tags in one pass and one copy. The original code runs several regular expressions and joins the parts.

Rust returns the page to the original code when a tag is not complete, has no address, contains a line break after its first value or a byte outside ASCII, or when a removed block could join the parts of another tag. PHP then also throws the exceptions. As in the original code, a `/>` in a value ends the tag.

The [added tests](tests/SurrogateTagsTest.php) run on both backends. A local comparison of 1,600,000 random pages with the original classes found no difference; Rust decided 76% of the 3,200,000 results.

`process()` took these minimum times on an Apple silicon machine, in microseconds. They include the creation of the response, which takes 1.6 µs in PHP and 1.1 µs with the extension. "Before" is the extension without this change.

| Page | PHP | Before | Now |
| --- | ---: | ---: | ---: |
| 17 KB, one ESI tag and two removals | 7.0 | 5.9 | 3.3 |
| 6 KB, no ESI tag | 3.3 | 2.5 | 2.1 |
| 11 KB, one SSI tag | 4.0 | 3.1 | 2.6 |

## Request attributes of a route

[RouterListener](../src/Symfony/Component/HttpKernel/EventListener/RouterListener.php) still calls the matcher, the logger and the bags. After an ordinary match, [Rust](src/http_kernel/router_listener.rs) adds the parameters to the attributes and sets `_route_params` in one call. It also joins the URI that the listener logs.

Both functions need an exact `Request`. The first one needs an exact `ParameterBag`, and the second an exact `RequestContext`. A default query, a route mapping, a reference, an own `_route_params` parameter or an attribute whose replacement could call a destructor stays in PHP. The bag receives a complete array or keeps the previous one, so a refusal has no effect.

The [added tests](tests/RouterListenerTest.php) run on both backends. A local comparison of 120,000 random sequences of one to three requests with the original listener found no difference with or without the extension. They cover the three kinds of matchers, subclasses of requests, bags and contexts, property hooks, trusted proxies, references, destructors and every exception of the matcher.

`onKernelRequest()` took these median times over five alternating rounds on an Apple silicon machine, in microseconds, on a new request each time. They include the [context](ROUTING.md), read once here and once by the matcher. "Before" is the extension without these changes.

| Request | PHP | Before | Now |
| --- | ---: | ---: | ---: |
| `POST`, static route | 8.71 | 3.42 | 2.83 |
| `GET`, one parameter | 8.96 | 3.71 | 3.13 |
| `GET`, query string | 10.54 | 3.67 | 3.13 |

A route with a default query or a mapping gains nothing from the first function, and stays 55% to 66% below PHP in instructions.

With the [direct reset calls](DEPENDENCY_INJECTION.md#calls-without-a-list), three complete API requests took 63.5, 92.3 and 84.2 µs, against 66.4, 94.9 and 86.6 µs before, and 186.8, 598.9 and 146.4 µs in PHP. The matcher is now most of the listener.
