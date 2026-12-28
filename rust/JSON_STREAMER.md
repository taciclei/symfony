# JsonStreamer in Rust

`JsonStreamReader` reads a list from a stream one element at a time. For that, [Splitter](../src/Symfony/Component/JsonStreamer/Read/Splitter.php) finds where each element starts and ends, then [Decoder](../src/Symfony/Component/JsonStreamer/Read/Decoder.php) decodes this part and checks that no object has a key twice. [Rust](src/json_streamer.rs) now finds the elements and counts the keys.

A type without nested details, such as an `array` property without a PHPDoc type, makes the generated reader split each object key by key instead of decoding it at once.

## Reading: what Rust handles

- The complete elements of a root list or object, after the first one, in the chunks that PHP reads. The first call returns up to 4 elements, and the next ones up to 256, so that a consumer that stops early does not pay for the whole chunk.
- Whole objects and lists of at most 64 KB inside the document, with their keys. Rust returns 8 elements, then up to the 64th, the 512th and so on. The hashes that find a repeated key have a random seed, as in PHP.
- The search for duplicate keys in the decoded elements.

## Reading: what PHP keeps

- The first and last elements of the root, and the elements that two chunks share.
- The next elements of a list or object once they exceed 2 KB on average, since PHP is as fast for these.
- Nested collections of more than 64 KB, and those whose own nested collections are tracked.
- Every error, after the same elements as before.
- `json_decode()`, the generated readers, and the creation of the objects.
- The search for duplicate keys when `pcre.backtrack_limit` is lower than its default value and than the length of the element.

Reading a root of a few elements costs up to 0.1 µs more in `Splitter`.

Reading a text instead of a stream does not use this code.

## Writing: what Rust handles

`JsonStreamWriter` generates a PHP file for each type. When PHP would load this file, [Rust](src/json_streamer/plan.rs) reads it and turns it into a list of steps, then [runs them](src/json_streamer/writer.rs) up to the next chunk. The generated file does not change, so a cache written with the extension works without it, and the opposite.

- The same text, in chunks with the same sizes and keys. The data is read only when a chunk is asked for.
- Lists, dictionaries, iterators, generators, nested and recursive objects, unions, null properties and enums.
- `DateTimeValueObjectTransformer` without a time zone, and `UuidValueObjectTransformer` and `UlidValueObjectTransformer` with the canonical format. Rust calls the other transformers, the hooks and the iterators in the same order as PHP. With `JsonStreamWriter::create()`, it asks the container only once for each transformer.
- Arrays without objects, and their errors: malformed text, infinite numbers, recursion and depth. PHP still encodes the arrays that contain an object. The first array of a property that has one can be encoded twice. The next arrays of this property then stay in PHP.
- Objects nested in others. Each level has its own state, so a chunk costs the same at any depth.

## Writing: what PHP keeps

- The generation of the file, and the check that it is up to date.
- Empty and null values.
- Types that have too little to write, such as a scalar, an object of three properties or fewer, or an object whose properties mostly have a PHP transformer. The transformers of `DateTimeZone`, `DateInterval`, `GMP` and `BcMath\Number` are in PHP.
- Types with a function or a static method as a transformer.
- Any generated line that Rust does not know.

The choice is made once per type, before anything is written. A few cases stay a little slower than PHP: a small document that ends with an encoding error costs 0.15 to 0.3 µs more, and the first use by a new writer of a type that stays in PHP about 0.15 µs more.

## Writing: what differs from PHP

- The objects that only the writer holds, such as those that a hook or an iterator creates, can be destroyed earlier or in another order. This also happens when the write succeeds: the last one is destroyed before the last chunk is returned, instead of after it.
- The message of a `TypeError` raised by the call of a transformer does not end with `, called in … on line …`. The file, the line and the trace of an error differ too.
- A container that returns an object without a public `transform()` method, and an iterable object that is not `Traversable` and changes between two chunks, do not give exactly the same result.

## Checks

The added tests for [reading](tests/JsonStreamSplitTest.php) and [writing](tests/JsonStreamWriteTest.php) run on both backends. The 997 tests of the component give the same results with and without the extension.

A local comparison of 360,000 random lists and objects, a third of them damaged, found no difference with the original classes in elements, errors and duplicate keys. Another 200,000 ran after the root objects were added. They contained difficult strings, unusual spaces, elements around the chunk size and nesting around the limit of 512 levels.

For writing, local comparisons on the final code ran 264,000 random documents: classes, hooks, iterators and transformers, and arrays with difficult strings, references, errors and up to 514 levels. The chunks, the errors and the calls of PHP code were the same. Only the order in which some objects are destroyed differed, as described above.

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

A write to a text, with a writer that has already been used (lowest of several alternating series). The products have a nested object, and the second line of the table adds a UUID and two dates:

| Write | PHP | Extension |
| --- | ---: | ---: |
| 20 products | 17.6 | 6.2 |
| 20 products with a UUID and dates | 41.5 | 17.8 |
| 100 products | 80.8 | 25.9 |
| 1 product | 1.87 | 1.48 |
| 1 order of 10 lines | 13.7 | 5.0 |
| 2,000 objects of four properties, read in chunks | 732 | 158 |
| 2,000 objects of four properties from a generator | 809 | 277 |

About 1.2 µs of each write is the choice of the generated file, which stays in PHP.
