# JsonStreamer in Rust

`JsonStreamReader` reads a list from a stream one element at a time. For that, [Splitter](../src/Symfony/Component/JsonStreamer/Read/Splitter.php) finds where each element starts and ends, then [Decoder](../src/Symfony/Component/JsonStreamer/Read/Decoder.php) decodes this part and checks that no object has a key twice. [Rust](src/json_streamer.rs) now finds the elements and counts the keys.

A type without nested details, such as an `array` property without a PHPDoc type, makes the generated reader split each object key by key instead of decoding it at once.

## What Rust handles

- The complete elements of a root list or object, after the first one, in the chunks that PHP reads. The first call returns up to 4 elements, and the next ones up to 256, so that a consumer that stops early does not pay for the whole chunk.
- Whole objects and lists of at most 64 KB inside the document, with their keys. Rust returns 8 elements, then up to the 64th, the 512th and so on. The hashes that find a repeated key have a random seed, as in PHP.
- The search for duplicate keys in the decoded elements.

## What PHP keeps

- The first and last elements of the root, and the elements that two chunks share.
- The next elements of a list or object once they exceed 2 KB on average, since PHP is as fast for these.
- Nested collections of more than 64 KB, and those whose own nested collections are tracked.
- Every error, after the same elements as before.
- `json_decode()`, the generated readers, and the creation of the objects.
- The search for duplicate keys when `pcre.backtrack_limit` is lower than its default value and than the length of the element.

Reading a root of a few elements costs up to 0.1 µs more in `Splitter`.

Reading a text instead of a stream, and writing, do not use this code.

## Checks

The [added tests](tests/JsonStreamSplitTest.php) run on both backends. The 997 tests of the component give the same results with and without the extension.

A local comparison of 360,000 random lists and objects, a third of them damaged, found no difference with the original classes in elements, errors and duplicate keys. Another 200,000 ran after the root objects were added. They contained difficult strings, unusual spaces, elements around the chunk size and nesting around the limit of 512 levels.

## Measurements

Times in µs on an Apple silicon machine with PHP 8.5.6 and CLI OPcache. The products have a few properties, one of them an object and one a list.

When all types are known, the reader decodes each product at once (lowest of 15 rounds):

| Read from a stream | PHP | Extension |
| --- | ---: | ---: |
| 1 product | 12.3 | 11.3 |
| 20 products | 85.0 | 56.6 |
| 1,000 products | 3,768 | 2,202 |

When the list is an `array` without details, the reader splits each product key by key (medians from the [performance report](PERFORMANCE.md#json-streamer-calls)):

| Read from a stream | PHP | Extension |
| --- | ---: | ---: |
| 1 product | 19.2 | 14.4 |
| 20 products | 225 | 111 |
| 1,000 products | 11,181 | 4,938 |

When the root is an object of 1,000 cities, `{"city1": {"name": "City 1", "quantity": 1}, …}`, the whole read takes 1,206 µs instead of 1,902 µs in the same report.

`json_decode()` and the creation of the objects take most of the remaining time.
