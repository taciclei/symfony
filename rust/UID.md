# Uid in Rust

An API that exposes short identifiers converts each of them from the binary format of the database to base 58 or base 32, and back. [Rust](src/uid.rs) now does these conversions between the binary, base 58, base 32 and RFC 9562 formats, for `Uuid` and `Ulid`:

- `toBase58()`, `toBase32()` and `toRfc4122()`, and `toBinary()` for `Ulid`;
- `fromString()`, `fromBinary()`, `fromBase58()`, `fromBase32()` and `fromRfc4122()`, when the format of the object is another one.

## What PHP keeps

- The generation of identifiers, their dates and the choice of the class.
- UUIDs that are already in the RFC 9562 format, and ULIDs in base 32: there is nothing to convert.
- Invalid identifiers. Rust refuses them, and the original code gives its usual answer.

The results and the errors do not change. Without the extension, the original algorithms run.

## Checks

The [added tests](tests/UidConversionTest.php) run on both backends. A local random comparison with the original classes compared more than 20 million results, for valid, invalid and extreme identifiers, and found no difference. The suite of Uid gives the same results with and without the extension.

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
