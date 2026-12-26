# Error responses in Rust

An error response needs the flattened trace of its exception, and the attributes that set its log level and status. [Rust](src/error_handler.rs) now does two parts of this work:

- `FlattenException::setTrace()` builds all the frames in one call;
- `ErrorListener` skips its search through the class, its parents and its interfaces when none of them has an attribute. This reads the classes directly, without any cache, so that it also works with PHP-FPM.

## What PHP keeps

- Traces with arguments, which production settings remove (`zend.exception_ignore_args`), and arrays that are not lists. When only the last frame of a long trace has arguments, the check costs about 10% more.
- Classes with an attribute, whatever it is.

## Checks

The [added tests](tests/ErrorResponseTest.php) run on both backends. A local random comparison of 360,000 traces with the original class found no difference. The suites of ErrorHandler and HttpKernel give the same results with and without the extension.

## Measurements

Medians from the [performance report](PERFORMANCE.md#error-calls), in µs, on an Apple silicon machine with PHP 8.5.6:

| Call | PHP | Extension |
| --- | ---: | ---: |
| `setTrace()` with 5 frames | 1.42 | 1.06 |
| `setTrace()` with 50 frames | 11.94 | 7.61 |
| `logKernelException()` | 1.95 | 0.72 |

In the small JSON API of [the serializer page](SERIALIZER.md):

| Whole request (median of 3 runs, µs) | Extension before | Extension now |
| --- | ---: | ---: |
| Missing page (404) | 80.0 | 77.0 |
| Invalid data (422) | 122.8 | 118.5 |
