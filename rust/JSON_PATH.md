# JsonPath in Rust

[JsonCrawler::find()](../src/Symfony/Component/JsonPath/JsonCrawler.php) first gives the query and the JSON text to [Rust](src/json_path.rs), which decodes the text with the decoder of PHP and follows the query in one call. The original crawler reads each filter operand again for each element.

## What Rust handles

- Names, indexes, slices, wildcards, lists of these and descendants (`..`).
- Filters with comparisons, existence tests, `!`, `&&`, `||` and parentheses.
- `length()` and `count()` on a path of the current element, on the left of a comparison.

## What PHP keeps

- Every error, including those of invalid JSON.
- `match()`, `search()`, `value()`, custom functions or metadata of functions, and absolute queries in a filter.
- The comparison of two arrays or objects, and filters listed with other selectors.
- Names outside ASCII without quotes, escapes in strings, and strings with characters that separate the parts of a query, such as a comma.
- Filter paths of several segments that start with a bracket, such as `@['a'].b`.
- Documents of more than 128 levels, because the native stack of a Fiber can be small.
- Filters of more than 64 conditions, and a comparison with a negative number just before `&&` or `||`, which the original refuses.
- JSON in a stream, and an internal encoding other than UTF-8.
- Queries of more than 1,000 bytes, and those that come close to the limit of visited nodes.

Rust recognizes most of these queries before it decodes the text. An invalid document, a deep document, two compared containers and a reached limit make PHP start again, so their time in Rust is lost.

## Checks

The [added tests](tests/JsonPathQueryTest.php) run on both backends. The 1,968 tests of the component, with the RFC 9535 compliance suite, give the same results with and without the extension.

A local comparison of 1,360,000 random queries on random documents with the original component found no difference in results or errors. Rust answered 741,000 of them. Two generators wrote these queries: one mixes valid and invalid syntax, and the other stays close to what Rust accepts.

## Measurements

Median times in µs, on an Apple silicon machine with PHP 8.5.6, from the [performance report](PERFORMANCE.md#json-path-calls). The catalog has 100 products in 9.6 KB of JSON.

| Query | PHP | Extension |
| --- | ---: | ---: |
| `$.data.user.email` in a small document | 5.4 | 1.0 |
| `$.items[42].name` in the catalog | 81 | 75 |
| `$.items[*].name` | 107 | 79 |
| `$..paris` | 210 | 86 |
| `$.items[?@.price > 100].id` | 448 | 84 |
| `$.items[?@.price > 100 && @.stock.paris < 90].name` | 655 | 87 |
| `$.items[?match(@.name, "Product 1.*")].id`, which stays in PHP | 549 | 561 |

Decoding the catalog takes most of the remaining time.
