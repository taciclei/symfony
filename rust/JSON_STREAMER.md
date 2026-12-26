# JsonStreamer in Rust

`JsonStreamReader` reads a list from a stream one element at a time. For that, [Splitter](../src/Symfony/Component/JsonStreamer/Read/Splitter.php) finds where each element starts and ends, then [Decoder](../src/Symfony/Component/JsonStreamer/Read/Decoder.php) decodes this part and checks that no object has a key twice. [Rust](src/json_streamer.rs) now finds the elements and counts the keys.

A type without nested details, such as an `array` property without a PHPDoc type, makes the generated reader split each object key by key instead of decoding it at once.

## What Rust handles

- The complete elements of a list, after the first one, in the chunks that PHP reads. The first call returns up to 4 elements, and the next ones up to 256, so that a consumer that stops early does not pay for the whole chunk.
- Whole objects and lists of at most 64 KB inside the document, with their keys. Rust returns 8 elements, then up to the 64th, the 512th and so on. The hashes that find a repeated key have a random seed, as in PHP.
- The search for duplicate keys in the decoded elements.

## What PHP keeps

- The first and last elements of the root list, and the elements that two chunks share.
- Root objects, larger nested collections, and those whose own nested collections are tracked.
- Every error, after the same elements as before.
- `json_decode()`, the generated readers, and the creation of the objects.
- The search for duplicate keys when `pcre.backtrack_limit` is lower than its default value and than the length of the element.

Reading a text instead of a stream, and writing, do not use this code.

## Checks

The [added tests](tests/JsonStreamSplitTest.php) run on both backends. The 997 tests of the component give the same results with and without the extension.

A local comparison of 360,000 random lists and objects, a third of them damaged, found no difference with the original classes in elements, errors and duplicate keys. They contained difficult strings, unusual spaces, elements around the chunk size and nesting around the limit of 512 levels.

## Measurements

Lowest of 15 rounds in µs, on an Apple silicon machine with PHP 8.5.6 and CLI OPcache. The products have five properties, one of them an object and one a list. The [performance report](PERFORMANCE.md#json-streamer-calls) has other cases.

| Read from a stream | PHP | Extension |
| --- | ---: | ---: |
| 1 product | 11.9 | 11.2 |
| 20 products | 83.6 | 55.4 |
| 1,000 products | 3,739 | 2,191 |
| 1,000 products as an iterable | 3,751 | 2,193 |

`json_decode()` and the creation of the objects take most of the remaining time.
