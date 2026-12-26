# Mime headers in Rust

Each header of an e-mail or of a multipart form is encoded, then cut into lines. PHP does this word by word and, for accents, character by character. [Rust](src/mime.rs) now does both in one call each.

## What Rust handles

- The Q encoding of `QpMimeHeaderEncoder` and `QpEncoder`, and the file names of `Rfc2231Encoder`, for valid UTF-8.
- The lines of the header classes of Symfony. A header whose text needs no encoding skips the search word by word.

## What PHP keeps

- Other charsets, and the repair of broken UTF-8. These calls cost up to 0.07 µs more, less than the saving on the lines of the same header.
- Subclasses of `UnstructuredHeader`, `QpEncoder` and `AbstractHeader`, which can change the tokens or the safe characters.
- The bodies, which already use `quoted_printable_encode()` and `base64_encode()`.
- The header and part objects, which take most of the remaining time.

## Checks

The [added tests](tests/MimeHeaderTest.php) run on both backends. The suites of Mime and Mailer give the same results with and without the extension.

Local random comparisons with the original code found no difference: 300,000 texts with the three encoders, in several charsets and line lengths, and 600,000 whole headers.

## Measurements

Medians from the [performance report](PERFORMANCE.md#mime-calls), in µs, on an Apple silicon machine with PHP 8.5.6:

| Call | PHP | Extension |
| --- | ---: | ---: |
| Three headers and a short text | 13.8 | 8.4 |
| The same with an accented subject of 40 characters | 33.6 | 14.0 |
| One header with 20 references | 11.0 | 0.9 |
| The parts of a form with 20 fields | 194 | 143 |
| The parts of a form with a file whose name has accents | 22.7 | 17.5 |
