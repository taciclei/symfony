# Uid in Rust

An API that exposes short identifiers converts each of them from the binary format of the database to base 58 or base 32, and back. [Rust](src/uid.rs) now does these conversions between the binary, base 58, base 32 and RFC 9562 formats, for `Uuid` and `Ulid`:

- `toBase58()`, `toBase32()` and `toRfc4122()`, and `toBinary()` for `Ulid`;
- `fromString()`, `fromBinary()`, `fromBase58()`, `fromBase32()` and `fromRfc4122()`, when the format of the object is another one.

Doctrine and Serializer create one `Uuid` for each identifier that they read. Rust now also:

- creates the object of `Uuid::fromString()` and `Ulid::fromString()`, from any format. It chooses the class from the version and the variant, as PHP does;
- checks the text in the constructors of `Uuid`, and in `Uuid::isValid()`;
- reads the text for `Uuid::toBinary()`.

## What PHP keeps

- The generation of identifiers and their dates.
- Subclasses of `Uuid` and `Ulid`: their constructors run, and only the check of the text is in Rust.
- The first identifier of each class in a request, because Rust never calls the autoloader.
- Invalid identifiers. Rust refuses them, and the original code gives its usual answer.

The results and the errors do not change. Without the extension, the original algorithms run.

## Checks

The added tests of the [conversions](tests/UidConversionTest.php) and of the [objects](tests/UidCreationTest.php) run on both backends. A local random comparison with the original classes compared more than 20 million results, for valid, invalid and extreme identifiers, and found no difference. The suite of Uid gives the same results with and without the extension.

The version and the variant of a UUID were also compared for all the values of their two bytes, and each byte of a UUID was replaced by the 255 others.

`Uuid::fromString()` now loads the class of the result only. It used to load the classes of the lower versions as well.

The first conversion of a binary identifier no longer loads `BinaryUtil` to look for the extension. In PHP-FPM, this load took about 14,000 instructions per request, with and without the extension.

## Measurements

Medians from the [performance report](PERFORMANCE.md#uid-calls), on an Apple silicon machine with PHP 8.5.6:

| Conversion, in µs | PHP | Extension |
| --- | ---: | ---: |
| UUID to base 58 | 1.60 | 0.22 |
| UUID from base 58 | 1.39 | 0.47 |
| UUID to base 32 | 0.49 | 0.20 |
| UUID from binary | 0.52 | 0.40 |
| ULID to binary | 0.39 | 0.09 |
| ULID to RFC 4122 | 0.56 | 0.15 |
| ULID from binary | 0.50 | 0.22 |
| List of 100 ULIDs, from binary to base 58 | 259.99 | 34.81 |

Instructions per call of a closure, which itself takes about 300 of them, with OPcache:

| Call | Original | Before | Extension |
| --- | ---: | ---: | ---: |
| `Uuid::fromString()`, 16 bytes | 8,058 | 6,069 | 1,585 |
| `Uuid::fromString()`, version 7 in RFC 9562 | 4,623 | 4,623 | 1,404 |
| `new UuidV7()`, RFC 9562 | 3,347 | 3,347 | 2,198 |
| `Uuid::isValid()` | 2,867 | 2,877 | 1,416 |
| `Uuid::toBinary()` | 2,161 | 2,161 | 983 |
| `Uuid::toBase58()` | 26,071 | 3,521 | 2,377 |
| `Ulid::fromString()`, 16 bytes | 8,183 | 3,049 | 1,604 |
| `Ulid::fromString()`, base 32 | 5,264 | 5,272 | 1,710 |
| `Ulid::toBinary()` | 6,701 | 1,411 | 1,033 |

"Before" is the extension without the functions that create the objects. Without OPcache, some calls take up to 5% more instructions than the original: `new UuidV7()`, `toBinary()` and a few others without the extension, and the errors of short texts with it. The conversions of a `Ulid` or of a subclass can take up to 10% more than with the previous extension, but fewer than the original.

When a request reads a nil identifier only, once to three times, the extension takes about 600 more instructions than PHP to find the class, or 0.6% of the cost of loading the classes. PHP loads no other class for these identifiers, so there is less to save.
