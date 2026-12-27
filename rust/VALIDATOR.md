# Validator in Rust

[RecursiveValidator::validate()](../src/Symfony/Component/Validator/Validator/RecursiveValidator.php) first asks [Rust](src/validator.rs) to check the whole value. Rust returns that the value is valid, or [describes each violation](src/validator/violations.rs): its constraint, message, parameters, path, invalid value, plural and code. PHP then creates the violations with the usual `ConstraintViolationBuilder`, which translates the messages. If a single part of the value is not certain, Rust returns false before any effect, and the original code validates everything.

## What Rust handles

- One group or a list of groups, as `validationGroups` of `#[MapRequestPayload]` gives them. In a loop on one object, `validate($order, null, ['Default', 'create'])` takes 0.6 µs instead of 12 µs.
- Objects with constraints on their properties, nested objects with `Valid`, and arrays of objects.
- `NotBlank`, `NotNull`, `Length`, `Email` in its HTML5 modes, `Positive`, `Negative`, `GreaterThan`, `LessThan` and their variants, `Range`, `Choice`, `Count`, `Type` with built-in types, and `Regex` with a pattern that PHP has already compiled.
- `Uuid`, strict or not, with any list of versions, and `Ulid` in its three formats.
- `EqualTo`, `NotEqualTo`, `IdenticalTo` and `NotIdenticalTo` between two numbers, texts or booleans, `IsTrue`, `IsFalse` and `IsNull`.
- `Url` for ASCII texts of up to 1,000 bytes, `Date`, `Json` up to 64 KiB, and `Ip` in the versions `4`, `6` and `all`. PHP still parses the JSON with `json_validate()`, so `json_last_error()` does not change. Rust calls it last, when nothing else can leave the object to PHP, so no JSON is parsed twice. An object with a `Json` constraint and a translator that Rust does not know stays with PHP.
- `All` when each item is a number, a text, a boolean or null, with the constraints above, and `Unique` for the same items except floats.

## What PHP keeps

- Every exception, and the creation and translation of each violation.
- Invalid values if the application replaces the translator, its formatter or `Translator` itself, because this code could change the objects. Rust knows `Translator`, the service of applications, `IdentityTranslator` and the default translator of `ValidatorBuilder`. The translators of the debug mode are left to PHP.
- Explicit constraints, group sequences, group names that start with a digit or a dash, constraints on a class or a getter, custom constraints, callbacks, normalizers and composite constraints other than `All`.
- `DateTime`, constraints with the data of Intl such as `Currency` and `Country`, comparisons of dates, and objects that are converted to a text.
- URLs with an IPv6 address, other characters than ASCII, a port of five digits or a protocol that is a pattern, IPv6 addresses that Rust does not recognize, and the private or public versions of `Ip`.
- Validators that an application replaces or extends, and lazy, traversable or partly initialized objects.
- Every validation of an application with its own object initializer. The one of DoctrineBundle is [supported](#doctrine).
- The first validation of each class in a request. With PHP-FPM, a request that validates one object therefore gains nothing. A worker keeps this state between requests.

A lazy object of PHP can also give another result. When PHP reads a property of the class for the first time through reflection, it initializes the object, and later it does not. Rust can make that first read unnecessary.

PHP code can also read these reflections before the first validation, with `isPublic()` of the metadata for example. Rust then assumes that PHP has already read the property.

With initializers, the first call only lists the objects, and `symfony_rust_violations()` then describes the violations.

After five refusals in a row for the same class, Rust leaves the next values of this class to PHP, and tries again after 2 to 64 values. A constraint that Rust does not know has this effect at once. An object that only PHP can validate therefore costs almost nothing more.

One notice can be missing. PHP repeats the deprecation of an encoding such as `HTML-ENTITIES` when a UTF-8 text was checked in between. Rust does the same after a validation by PHP, but does not see that the application itself has used mbstring with such an encoding.

## Doctrine

DoctrineBundle registers an [initializer](../src/Symfony/Bridge/Doctrine/Validator/DoctrineInitializer.php) that loads a lazy entity before its validation. Rust first lists the objects of the value. PHP calls the initializer for each of them, in the usual order, and Rust then checks the value again. If the initializer attached another object, the original code runs and calls the initializer a second time, which does nothing for an object that Doctrine has already loaded. PHP also keeps native lazy objects and the generated proxies of older versions. If an initializer empties a text that a `Regex` constraint has just accepted, `preg_last_error()` can be reset although the original code would keep it. Doctrine does not change an object that is already loaded.

With DoctrineBundle in the API below, creating an order takes 187.1 µs with the original Symfony, 104.6 µs with the extension before and 73.5 µs now (median of 6 alternating runs).

## Performance

Whole requests of a small JSON API with FrameworkBundle and SecurityBundle, in one process that stays in memory. PHP 8.5.6 with OPcache on macOS arm64, in µs. Each value is the median of 8 alternating runs, and each run gives the 5th percentile of 2,000 requests:

| Request | Original Symfony | Extension before | Extension now |
| --- | ---: | ---: | ---: |
| Create an order with three lines (201) | 174.4 | 93.3 | 63.7 |
| List with a validated query string | 561.8 | 154.1 | 142.1 |
| Invalid order (422) | 205.4 | 153.1 | 153.1 |

The responses are identical. The validation of the order itself took 22.4 µs before and takes 0.8 µs now.

These values are from the version that only proved that an object is valid. Since Rust also describes the violations, the invalid order takes 130.3 µs, against 154.1 µs just before and 208.8 µs with the original Symfony, measured in the same way. The other requests did not change by more than 1 %.

Validations alone, in a loop on the same object, with the 5th percentile of 400 calls and the median of 7 alternating runs, in µs:

| Value | Original Symfony | Extension before | Extension now |
| --- | ---: | ---: | ---: |
| Order with one line, wrong address | 19.8 | 20.3 | 1.9 |
| Order with three lines, everything wrong | 41.0 | 41.2 | 12.0 |
| Order with 100 lines, one wrong | 541.2 | 559.4 | 19.7 |
| List of 100 lines, one wrong | 529.0 | 538.3 | 19.3 |
| Object with custom constraints only | 8.00 | 8.17 | 8.04 |
| Valid order with three lines | 29.8 | 1.1 | 1.2 |

One constraint that Rust did not know used to leave the whole object to PHP. These values are from the constraints added last, in µs. Each value is the minimum of 15 series in one process, on the same machine:

| Value | Original Symfony | Extension before | Extension now |
| --- | ---: | ---: | ---: |
| Order with three lines and a `Uuid` | 33.8 | 33.3 | 1.4 |
| Order with 50 lines and a `Uuid` | 331.7 | 325.2 | 10.6 |
| Order with `Uuid`, `Url`, `Date`, `EqualTo` and `IsTrue` | 42.6 | 42.1 | 1.8 |
| The same order with four violations | 45.3 | 45.4 | 5.4 |
| Order with a list checked by `All` and `Unique` | 40.9 | 41.4 | 1.7 |
| Query string with a `Uuid` | 9.3 | 9.3 | 0.6 |
| Order with a URL that only PHP can check | 42.6 | 43.0 | 42.9 |
| Order without any of these constraints | 28.9 | 1.24 | 1.23 |

A comparison of about 2,500,000 random validations of these constraints, with and without the extension, found the same violations, exceptions, warnings and last errors of PCRE and JSON. About 1,050,000 of them used the initializer of Doctrine. Long lists that `Unique` finally leaves to PHP cost a little more: 10,000 integers and one float take 1.5% more processor instructions than PHP alone. The [tests](tests/ScalarConstraintsTest.php) run on both backends.

A comparison of about 270,000 random validations with the original source found the same violations, exceptions, warnings and state. So did about 216,000 more with the initializer of Doctrine and a test registry. The [tests](tests/ValidObjectTest.php) run on both backends. Another 576,000 validations, many of them with groups, found no difference either. For the violations, 1,746,001 random validations gave the same result except one: the case of `preg_last_error()` described with [Doctrine](#doctrine), with the same violations. The [tests of the violations](tests/ViolationsTest.php) compare every field with the original code.
