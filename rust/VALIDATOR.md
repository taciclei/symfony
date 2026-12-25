# Validator in Rust

[RecursiveValidator::validate()](../src/Symfony/Component/Validator/Validator/RecursiveValidator.php) first asks [Rust](src/validator.rs) whether the whole value is certainly valid. If so, it returns an empty list of violations. In every other case Rust returns false before any effect, and the original code validates the value and writes the messages.

## What Rust handles

- Objects with constraints on their properties, nested objects with `Valid`, and arrays of objects.
- `NotBlank`, `NotNull`, `Length`, `Email` in its HTML5 modes, `Positive`, `Negative`, `GreaterThan`, `LessThan` and their variants, `Range`, `Choice`, `Count`, `Type` with built-in types, and `Regex` with a pattern that PHP has already compiled.

## What PHP keeps

- Every violation and every exception.
- Explicit constraints and groups, group sequences, constraints on a class or a getter, custom constraints, callbacks, normalizers and composite constraints such as `All`.
- Validators that an application replaces or extends, and lazy, traversable or partly initialized objects.
- **Every validation of an application with an object initializer. DoctrineBundle registers one, so such an application gains nothing yet.**
- The first validation of each class in a request. With PHP-FPM, a request that validates one object therefore gains nothing. A worker keeps this state between requests.

One notice can be missing. PHP repeats the deprecation of an encoding such as `HTML-ENTITIES` when a UTF-8 text was checked in between, and Rust does not call mbstring for that check.

## Performance

Whole requests of a small JSON API with FrameworkBundle and SecurityBundle, in one process that stays in memory. PHP 8.5.6 with OPcache on macOS arm64, in µs. Each value is the median of 8 alternating runs, and each run gives the 5th percentile of 2,000 requests:

| Request | Original Symfony | Extension before | Extension now |
| --- | ---: | ---: | ---: |
| Create an order with three lines (201) | 174.4 | 93.3 | 63.7 |
| List with a validated query string | 561.8 | 154.1 | 142.1 |
| Invalid order (422) | 205.4 | 153.1 | 153.1 |

The responses are identical. The validation of the order itself took 22.4 µs before and takes 0.8 µs now.

A comparison of about 270,000 random validations with the original source found the same violations, exceptions, warnings and state. The [tests](tests/ValidObjectTest.php) run on both backends.
