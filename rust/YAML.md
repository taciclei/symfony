# YAML documents

[Parser::parse()](../src/Symfony/Component/Yaml/Parser.php) first gives the document to [Rust](src/yaml.rs), which reads it in one pass and builds the PHP array directly. The original parser copies nested blocks and runs regular expressions on each line.

Rust reads block and flow collections, blocks of text, quoted and plain scalars, integers, decimals, exponents, octal and hexadecimal numbers, infinities, comments and custom tags such as `!tagged_iterator`. It returns all other documents to the original parser, which also reports all errors:

- `!php/const`, `!php/enum`, `!php/object` and the built-in tags that start with `!!`
- anchors, aliases, merge keys, quoted or plain text on several lines, and blocks of text whose header gives an indentation, such as `|2`
- dates, decimals with digit separators, integers of more than 18 digits, and keys that PHP writes in another way, such as `0x10`
- tabs, Windows line endings, the byte order mark and most document markers
- documents that are not a collection, and the `PARSE_OBJECT_FOR_MAP` flag

One such value returns the whole document to PHP, and the time that Rust used until then is lost. In the worst case measured, a `!php/const` on the last line, the document took 6.94 ms instead of 6.62 ms.

## Checks

The [added tests](tests/YamlDocumentTest.php) run on both backends. A local comparison of 4,000,000 random documents with the original parser found no difference in the 359,015 that Rust read. It reads 636 of the 676 valid YAML files below `src/`, also without a difference.

## Late refusals

A document with an anchor, an alias or a tag of PHP needs the original parser. A single scan finds these values before Rust reads the document, unless a quote or a comment comes first on the line. Such a document now takes the time of PHP, instead of 4.3% more when the value is at its end. The scan shares its pass with the check of the control characters, which vector instructions made faster: an accepted document of 2 KB takes 5% fewer instructions than before.

A date or an error at the end of a long document still costs those 4.3%. An empty document never reaches Rust. The parser reads its nesting limit without another call, which saves 180 instructions for every accepted document.

## Text and keys

Three common values used to return the whole document to PHP:

- blocks of text that start with `|` or `>`, with their `-` and `+` indicators;
- escape sequences such as `\u00e9` in double quotes, and `''` in single quotes;
- keys with spaces or brackets, such as `App\Clock $clock`, the usual way to name an autowired service.

Rust also reads more tagged texts in flow collections, such as `!service '@clock'`.

A local comparison of 4,500,000 random documents with these values found the same results and errors. The [tests](tests/YamlTextTest.php) run on both backends.

## Numbers

Rust evaluates these scalars in the order of `Inline::evaluateScalar()`: `0o644` is 420, `0644` keeps its text, `1_000` is 1000, `1e3` is a float, and `127.0.0.1` or `12:30` are strings. One of them used to return the whole document to PHP. A document of 300 services that ends with such a value takes 0.19 million instructions instead of 4.60, against 4.42 for PHP.

Rust now also refuses `[a:#b]` and a plain key with a colon in a flow mapping, such as `{12:30:45: 90}`, which it accepted while PHP reports an error. The [number](tests/YamlNumberTest.php) and [key](tests/YamlFlowKeyTest.php) tests run on both backends. A local comparison of 600,000 short documents made of pieces of numbers found no difference.

## Measurements

Minimum times on an Apple silicon machine, in milliseconds, for 300 autowired services, 300 aliases with a tag and 300 routes. The last row has 300 services with one `!tagged_iterator` each.

| Step | PHP | Extension |
| --- | ---: | ---: |
| Parse the services file | 5.59 | 0.25 |
| Load the services file | 8.69 | 3.44 |
| Parse the routes file | 5.21 | 0.20 |
| Load the routes file | 6.09 | 0.97 |
| Parse services with tagged iterators | 6.60 | 0.29 |

Symfony caches the container and the routes, so this gain applies when they are built: in development after a change, in tests, and during deployment. It does not change the time of a request in production.
