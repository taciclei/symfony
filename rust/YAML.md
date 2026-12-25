# YAML documents

[Parser::parse()](../src/Symfony/Component/Yaml/Parser.php) first gives the document to [Rust](src/yaml.rs), which reads it in one pass and builds the PHP array directly. The original parser copies nested blocks and runs regular expressions on each line.

Rust reads block and flow collections, quoted and plain scalars, integers, simple decimals and comments. It returns all other documents to the original parser, which also reports all errors:

- tags, anchors, aliases, merge keys, block scalars and text on several lines
- dates, exponents, other number bases and digit separators
- tabs, Windows line endings, document markers and the byte order mark
- documents that are not a collection, and the `PARSE_OBJECT_FOR_MAP` flag

One such value returns the whole document to PHP. The time that Rust used until then is lost: at most 0.23 ms for the services file below, which takes the original parser 5.6 ms.

## Checks

The [added tests](tests/YamlDocumentTest.php) run on both backends. A local comparison of 4,000,000 random documents with the original parser found no difference in the 345,587 that Rust read. It read 1,105 of the 1,375 valid documents found in the YAML files of this repository, also without a difference.

## Measurements

Minimum times on an Apple silicon machine, in milliseconds, for 300 autowired services, 300 aliases with a tag and 300 routes.

| Step | PHP | Extension |
| --- | ---: | ---: |
| Parse the services file | 5.61 | 0.23 |
| Load the services file | 8.94 | 3.23 |
| Parse the routes file | 5.22 | 0.20 |
| Load the routes file | 6.16 | 0.96 |

Symfony caches the container and the routes, so this gain applies when they are built: in development after a change, in tests, and during deployment. It does not change the time of a request in production.
