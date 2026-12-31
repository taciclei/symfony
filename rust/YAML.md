# YAML documents

[Parser::parse()](../src/Symfony/Component/Yaml/Parser.php) first gives the document to [Rust](src/yaml.rs), which reads it in one pass and builds the PHP array directly. The original parser copies nested blocks and runs regular expressions on each line.

Rust reads block and flow collections, quoted and plain scalars, integers, simple decimals, comments and custom tags such as `!tagged_iterator`. It returns all other documents to the original parser, which also reports all errors:

- `!php/const`, `!php/enum`, `!php/object` and the built-in tags that start with `!!`
- anchors, aliases, merge keys, block scalars and text on several lines
- dates, exponents, other number bases and digit separators
- tabs, Windows line endings, the byte order mark and most document markers
- documents that are not a collection, and the `PARSE_OBJECT_FOR_MAP` flag

One such value returns the whole document to PHP, and the time that Rust used until then is lost. In the worst case measured, a `!php/const` on the last line, the document took 6.94 ms instead of 6.62 ms.

## Checks

The [added tests](tests/YamlDocumentTest.php) run on both backends. A local comparison of 4,000,000 random documents with the original parser found no difference in the 359,015 that Rust read. It read 1,233 of the 1,375 valid documents found in the YAML files of this repository, also without a difference.

## Late refusals

A document with a block scalar, an anchor, an alias or a tag of PHP needs the original parser. A single scan finds these values before Rust reads the document, unless a quote or a comment comes first on the line. Such a document now takes the time of PHP, instead of 4.3% more when the value is at its end. The scan shares its pass with the check of the control characters, which vector instructions made faster: an accepted document of 2 KB takes 5% fewer instructions than before.

A date, an exponent, another base or an error at the end of a long document still costs those 4.3%. An empty document never reaches Rust. The parser reads its nesting limit without another call, which saves 180 instructions for every accepted document.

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
