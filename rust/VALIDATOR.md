# Validator in Rust

[RecursiveValidator::validate()](../src/Symfony/Component/Validator/Validator/RecursiveValidator.php) first asks [Rust](src/validator.rs) whether the whole value is certainly valid. If so, it returns an empty list of violations. In every other case Rust returns false before any effect, and the original code validates the value and writes the messages.

## What Rust handles

- One group or a list of groups, as `validationGroups` of `#[MapRequestPayload]` gives them. In a loop on one object, `validate($order, null, ['Default', 'create'])` takes 0.6 µs instead of 12 µs.
- Objects with constraints on their properties, nested objects with `Valid`, and arrays of objects.
- `NotBlank`, `NotNull`, `Length`, `Email` in its HTML5 modes, `Positive`, `Negative`, `GreaterThan`, `LessThan` and their variants, `Range`, `Choice`, `Count`, `Type` with built-in types, and `Regex` with a pattern that PHP has already compiled.

## What PHP keeps

- Every violation and every exception.
- Explicit constraints, group sequences, group names that start with a digit or a dash, constraints on a class or a getter, custom constraints, callbacks, normalizers and composite constraints such as `All`.
- Validators that an application replaces or extends, and lazy, traversable or partly initialized objects.
- Every validation of an application with its own object initializer. The one of DoctrineBundle is [supported](#doctrine).
- The first validation of each class in a request. With PHP-FPM, a request that validates one object therefore gains nothing. A worker keeps this state between requests.

A lazy object of PHP can also give another result. When PHP reads a property of the class for the first time through reflection, it initializes the object, and later it does not. Rust can make that first read unnecessary.

One notice can be missing. PHP repeats the deprecation of an encoding such as `HTML-ENTITIES` when a UTF-8 text was checked in between, and Rust does not call mbstring for that check.

## Doctrine

DoctrineBundle registers an [initializer](../src/Symfony/Bridge/Doctrine/Validator/DoctrineInitializer.php) that loads a lazy entity before its validation. Rust first lists the objects of a valid value. PHP calls the initializer for each of them, in the usual order, and Rust then checks the value again. If the initializer made it invalid or attached another object, the original code runs and calls the initializer a second time, which does nothing for an object that Doctrine has already loaded. PHP also keeps native lazy objects and the generated proxies of older versions. If an initializer empties a text that a `Regex` constraint has just accepted, `preg_last_error()` can be reset although the original code would keep it. Doctrine does not change an object that is already loaded.

With DoctrineBundle in the API below, creating an order takes 187.1 µs with the original Symfony, 104.6 µs with the extension before and 73.5 µs now (median of 6 alternating runs).

## Performance

Whole requests of a small JSON API with FrameworkBundle and SecurityBundle, in one process that stays in memory. PHP 8.5.6 with OPcache on macOS arm64, in µs. Each value is the median of 8 alternating runs, and each run gives the 5th percentile of 2,000 requests:

| Request | Original Symfony | Extension before | Extension now |
| --- | ---: | ---: | ---: |
| Create an order with three lines (201) | 174.4 | 93.3 | 63.7 |
| List with a validated query string | 561.8 | 154.1 | 142.1 |
| Invalid order (422) | 205.4 | 153.1 | 153.1 |

The responses are identical. The validation of the order itself took 22.4 µs before and takes 0.8 µs now.

A comparison of about 270,000 random validations with the original source found the same violations, exceptions, warnings and state. So did about 216,000 more with the initializer of Doctrine and a test registry. The [tests](tests/ValidObjectTest.php) run on both backends. Another 576,000 validations, many of them with groups, found no difference either.
