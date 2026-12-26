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

@@T@@
