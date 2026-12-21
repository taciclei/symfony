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

The [nine additional tests](tests/KernelEventSelectionTest.php) run in the boundary suite and again in the lifecycle suite. The latter also covers the two original integration scenarios and [controller destruction](integration-tests/KernelControllerLifetimeTest.php). Replacing a controller can release its last reference. Its destructor may change the arguments on the event, so the kernel must assign the new controller before reading those arguments. Both modes use the complete original HttpKernel suite. The preloaded backend also checks that the decision changes after listener registration. Making both registry entries mandatory in an isolated extension caused 23 errors and 55 failures in the original suite and three errors and four failures in the new cases, with and without preload. No test was changed for this check.

Local CLI and private FPM comparisons replayed 23,104 event sequences per configuration on pinned PHP, the PHP adapter and the extension. They varied the six listener registrations, changes after warmup, nested requests, controller errors, early responses, termination and propagation. All traces agreed, including CLI with tracing JIT and preload. Repeated registration, dispatch and removal over 131,072 iterations showed no increase in PHP memory usage after warmup in release or debug builds, with and without preload. That check measures Zend memory usage only.

## Local measurements

On macOS arm64 with PHP 8.5.6 and CLI OPcache, each backend ran 25 rounds of 7,000 operations per scenario. The medians below use microseconds per operation. The reference is the [pinned Symfony source](baseline.json).

| Scenario | PHP µs | Extension µs | Time saved |
| --- | ---: | ---: | ---: |
| Plain response | 7.661 | 4.796 | 37.40% |
| Early response | 3.895 | 2.256 | 42.09% |
| Response listener | 7.989 | 5.770 | 27.77% |
| Nested request | 14.595 | 9.203 | 36.94% |
| Handled exception | 10.505 | 7.517 | 28.45% |
| Observed lifecycle | 8.910 | 8.333 | 6.47% |
| Controller listener | 8.223 | 5.593 | 31.98% |
| All six listeners | 9.462 | 8.992 | 4.97% |

The all-listener case is sensitive to preload. With preload it took 1.78% longer in a separate 31-round run and 0.64% less time in a 55-round repeat. The extension won only 33 of those 55 rounds. Treat this case as inconclusive.

The [cached storefront](ROUTING.md#cached-storefront-controllers) replays 18 requests using the PHP container, Doctrine and Twig. Across 31 rounds of 54 sequences per backend the median fell from 3.857 to 3.424 ms without preload and from 3.878 to 3.664 ms with preload. These are local results for this application.
