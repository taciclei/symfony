# Serializer in Rust

`ObjectNormalizer` computes the attributes, groups and output names of a class again for each object. [Rust](src/serializer.rs) now resolves them once per class, groups and normalizer, keeps the result on the normalizer, and applies it to the other objects.

| 200 objects with 7 attributes (µs per object) | PHP | Extension |
| --- | ---: | ---: |
| `Serializer::normalize()` | 15.8 | 3.2 |
| `Serializer::denormalize()` | 70.5 | 8.5 |

These are the lowest of 15 rounds on PHP 8.5.6 with CLI OPcache, macOS arm64. The objects contain an accessor pair, a nested object, an enumeration and a date.

Whole requests of a small JSON API with FrameworkBundle and SecurityBundle, in one process that stays in memory (median of 7 alternating runs, µs):

| Request | Original Symfony | Extension before | Extension now |
| --- | ---: | ---: | ---: |
| List of 30 products (200) | 567.9 | 144.3 | 111.6 |
| One product from the cache (200) | 136.0 | 83.0 | 81.5 |
| Create an order (201) | 176.8 | 64.8 | 64.0 |

"Before" is the version that copied class names and looked up the normalizers through these copies. Arrays nested more than 64 levels continue in PHP.

Messenger adds its own option to each JSON message, which used to leave the whole message to PHP. One message of its transport serializer (median of 3 runs, 5th percentile of 8,000 calls, µs):

| Message | Original Symfony | Extension before | Extension now |
| --- | ---: | ---: | ---: |
| 3 properties, encode | 5.17 | 5.29 | 1.88 |
| 3 properties, decode | 14.71 | 14.71 | 2.83 |
| Date and nested object, three stamps, encode | 19.92 | 20.33 | 8.62 |
| Date and nested object, three stamps, decode | 52.33 | 52.54 | 18.79 |

## Lists, dates and getters

`Serializer::normalize()` hands an array of two items or more to Rust, which keeps the normalizer, the context and the plans for all its items. Dates with a format and no other option go to `DateTimeInterface::format()` without `DateTimeNormalizer`. When a public getter only returns a property, as in `return $this->name;`, Rust [reads the property](src/serializer/getter.rs). It calls the getter when the value does not have the declared type, when the property is unset, uninitialized, lazy or hooked, and when the method does anything else. A profiler or debugger does not see the getters that Rust skips.

Original Symfony and the extension, lowest of three processes with 40 rounds each, µs:

| `normalize()` | PHP | Extension |
| --- | ---: | ---: |
| 100 objects with two getters, one of them computed | 331.1 | 37.8 |
| 100 objects with two public properties | 318.6 | 15.2 |
| 100 objects with a date | 260.7 | 67.4 |
| 100 dates | 47.3 | 32.1 |
| 100 dates in another time zone | 69.3 | 63.7 |
| 100 enumeration cases | 16.7 | 9.3 |
| 100 objects with a custom normalizer | 16.0 | 8.8 |
| 1,000 integers | 135.6 | 12.0 |
| 2 integers | 0.44 | 0.27 |
| 2 `ArrayObject` | 1.12 | 1.15 |

PHP keeps arrays with an iterator among their items, which cost 0.03 µs more than before. The first object of a class in a new normalizer costs 28.2 µs instead of 26.3, and the second one already makes up for it (29.4 instead of 31.1 for both).

In the requests above, the list of 30 products now takes 87.7 µs, against 109.5 before this change and 565.6 in PHP (median of three runs, 5th percentile of 2,000 requests). The other requests did not change.

A random comparison of 440,000 calls with inherited, shadowed, hooked, lazy and mistyped properties, several kinds of dates and custom normalizers found no difference with PHP. The [tests](tests/NormalizedListTest.php) run on both backends.

A list remembers the kinds of values that [no normalizer supports](src/serializer/direct.rs). PHP publishes an empty answer before it has asked the normalizers, so another fiber can complete it while the list runs: Rust compares the answers after each call to PHP and forgets what it knew if they changed. `serialize()` remembers the plan of a class only when the answer of its normalizer is cached. `exit()` and the destruction of a suspended fiber pass through Rust without becoming an exception. The tests of [fibers](tests/FiberListTest.php), [destructors](tests/FiberDestructorTest.php) and [exits](tests/UncatchableExitTest.php) run on both backends.

## Normalizers that extend AbstractObjectNormalizer

The plans above need an exact `ObjectNormalizer`. Other normalizers, such as those of API Platform, extend `AbstractObjectNormalizer` and override some of its methods. [One call to Rust](src/serializer/attributes.rs) per object runs their two loops. It calls `getAttributeValue()`, the normalizers and the name converter in the same order as PHP, with the same arguments. It replaces the steps between them:

- `getAttributeNormalizationContext()` and `applyCallbacks()` are skipped when no attribute has a context, a callback or a path, and when the class does not override the methods that read them;
- `createChildContext()` is computed in Rust when it is not overridden and the context has a cache key and no `attributes` option. The contexts of the values of an object only differ by this key. They share one array, and Rust copies it again as soon as a normalizer keeps it;
- when the serializer is an exact `Serializer` that already knows which normalizers can support a type, Rust asks them itself. A normalizer of `*` that is not cacheable is still asked about each value, with the same context;
- scalars and lists of scalars that no normalizer supports are not sent to the serializer. Lists whose internal pointer has moved still are, since the serializer moves it back;
- [names](src/serializer/names.rs) that `MetadataAwareNameConverter` already resolved are read without serializing and hashing the groups for each attribute;
- the metadata of the class and its discriminator map come from the memory of their factory and resolver.

Rust decides before it calls any PHP code. The maximum depth, callbacks, `#[Context]`, `#[SerializedPath]`, other metadata factories and objects nested in more than 64 others keep the PHP loops for the whole object. The normalizer, its options, its serializer and its name converter are read again after each call, because PHP code can change them.

`Serializer::normalize()` also asks the normalizers that it already knows without `getNormalizer()`, for objects and scalars that do not come from these loops.

CPU instructions per object, with 5 attributes and OPcache. "Extension before" is the version of pull request 71, which kept the loops in PHP:

| `normalize()` | Original Symfony | Published extension | Extension before | Extension now | Without extension |
| --- | ---: | ---: | ---: | ---: | ---: |
| Normalizer that extends the class | 104,648 | 103,452 | 40,716 | 31,646 | 99,278 |
| The same, with a normalizer of `*` | 109,610 | 111,774 | 66,476 | 48,932 | 104,338 |
| Like API Platform: 9 attributes, 31 options, `*` | 214,283 | 215,804 | 132,424 | 100,660 | 205,126 |
| Without a serializer, 9 attributes | 127,730 | 128,272 | 48,714 | 37,974 | 119,450 |
| It overrides both context methods | 108,528 | 107,336 | 86,568 | 84,390 | 103,285 |
| `#[Context]` on one attribute | 113,636 | 112,436 | 92,562 | 90,244 | 108,249 |
| `#[SerializedPath]` on one attribute | 133,970 | 133,693 | 106,576 | 104,258 | 129,084 |
| Callback on one attribute | 129,234 | 127,846 | 107,172 | 105,002 | 123,864 |
| New serializer, factory and converter | 205,723 | 204,540 | 173,592 | 174,771 | 203,540 |
| `ObjectNormalizer` | 119,792 | 11,655 | 11,514 | 11,206 | 114,404 |
| An integer | 2,454 | 2,454 | 2,080 | 1,656 | 2,344 |
| An integer, with a normalizer of `*` | 3,116 | 3,116 | 2,752 | 2,316 | 3,022 |

No measured case of this table costs more than the original or the published extension. The first call of new services costs 0.7% more than before, since Rust finds none of the names in the memory of the converter. Names of groups that are neither text nor integers are also read in Rust, except enumerations, nested arrays and references, which PHP serializes.

Requests of the unmodified API Platform demo with SQLite and Redis, in one process that stays in memory (medians of 50 requests, 200 for one book and the new review, millions of CPU instructions per request):

| Request | Original Symfony | Without extension | Published extension | Extension before | Extension now |
| --- | ---: | ---: | ---: | ---: | ---: |
| 30 books, JSON-LD | 43.5 | 43.3 | 42.4 | 39.5 | 38.4 |
| 30 books, JSON | 60.6 | 60.4 | 59.0 | 55.9 | 55.0 |
| Search | 51.4 | 50.6 | 49.7 | 46.5 | 45.5 |
| One book | 3.63 | 3.64 | 3.02 | 2.81 | 2.78 |
| 30 reviews | 50.9 | 50.7 | 49.0 | 45.3 | 44.2 |
| 30 books for an administrator | 32.6 | 32.5 | 31.9 | 30.1 | 29.5 |
| New review | 17.2 | 17.3 | 16.2 | 15.5 | 15.5 |
| Invalid review | 6.68 | 6.72 | 5.90 | 5.72 | 5.69 |
| Unknown book | 2.54 | 2.54 | 1.88 | 1.74 | 1.72 |

The responses are identical. The runs of one series differ by up to 2%, so the columns without the extension and of the original are equal. The rest of the time is spent in API Platform and Doctrine.

Random comparisons of 170,000 and 200,000 cases found no difference with PHP in the values, the errors, or the order and arguments of the calls, except for two cases that are older than these loops: a generated cache key that also differs without the extension, and a [list](#lists-dates-and-getters) read in a fiber while another fiber is paused in the first question to a cacheable normalizer. They have child classes that override each of these methods or change their own services during the loop, several normalizers of scalars that keep or change their context, factories, resolvers and converters, errors in the middle of a loop, and fibers. The tests of the [loops](tests/NormalizedAttributesTest.php), of the [names](tests/NormalizedAttributeNamesTest.php) and of the [steps](tests/InheritedNormalizerTest.php) run on both backends.

`Serializer::serialize()` also asks its encoders fewer questions: when its encoder of JSON is a `JsonEncoder`, or a class that does not depend on the context, and nothing overrides the checks, Rust [knows the answers](src/serializer/json.rs). Values that stay in PHP, such as an object that implements `JsonSerializable`, used to cost up to 25% more than the original and now cost 5 to 17% less. The tests of [encoders](tests/KnownEncoderTest.php) and [known answers](tests/KnownAnswerTest.php) cover the encoders and serializers that must still be asked. The slowest of these cases, an encoder that depends on the context before the `JsonEncoder` and an object that a custom normalizer takes, costs 0.2% more than the original.

## JSON without intermediate arrays

`Serializer::serialize()` builds PHP arrays from the objects, and `json_encode()` reads them again. For the `json` format, [Rust](src/serializer/json.rs) writes the text while it reads the objects. Lowest of three processes on a busy machine, µs:

| `serialize()` | PHP | Extension, with arrays | Extension |
| --- | ---: | ---: | ---: |
| 1 object | 10.9 | 1.6 | 1.0 |
| 1 object with a date | 12.6 | 2.0 | 1.2 |
| 30 objects | 311 | 19.9 | 8.0 |
| 30 objects with a date | 360 | 32.3 | 9.6 |
| 300 objects with a date | 3,596 | 313 | 83 |
| 30 objects, invalid UTF-8 in the last one | 354 | 32.4 | 10.7 |
| 30 objects, `JSON_PRETTY_PRINT` | 364 | 33.2 | 27.2 |
| A text of 100 KB with accents | 277 | 274 | 124 |

A whole request that lists 30 products takes 605 µs with PHP, 92 µs with arrays, and 68 µs now.

The order of the calls does not change. `json_encode()` runs after all the getters, so Rust keeps for the end what could have an effect or an error:

- a value that Rust does not write, such as an object returned by a custom normalizer: PHP encodes only this value;
- numbers with decimals, if a getter could change `serialize_precision`;
- the first error, which `json_encode()` itself reports. `json_last_error()` and the exceptions are the usual ones.

RFC 3339 dates are written without `format()` when the offset is certain. PHP formats those that are close to a clock change or far in the future.

Before it calls any code, Rust leaves these cases to the usual path:

- other encoders than the exact `ChainEncoder`, `JsonEncoder` and `JsonEncode` classes;
- other flags than `JSON_HEX_*`, `JSON_UNESCAPED_*`, `JSON_PRESERVE_ZERO_FRACTION` and `JSON_THROW_ON_ERROR`;
- the options and classes that [the lists above](#limits) exclude.

This check costs up to 0.05 µs per call. Lists of `ArrayObject` or `JsonSerializable` results take up to 2% more time than with arrays, and still less than with PHP. If the code of such a value throws, the trace of the exception has fewer frames.

A random comparison of 276,000 calls with difficult values, options, getters and errors found no difference in the results, the order of the calls and the destructors. Rust wrote 33 to 43% of a sample of them. A comparison of 400,000 dates found none either. The [tests](tests/SerializedJsonTest.php) run on both backends.

## Default context, #[Context], UIDs and unions

Four common cases used to leave the whole object to PHP. Rust now handles them:

- `skip_null_values` in the default context, as in `framework.serializer.default_context`. A `circular_reference_handler` there is accepted too. PHP handles the object that closes a cycle and calls the handler.
- `#[Context]` with date options: `datetime_format`, `datetime_timezone`, `datetime_cast` and `datetime_force_timezone`, with or without groups. They apply to the whole value of the attribute, nested objects included, and other normalizers receive the same context and cache key as before. Any other option in the attribute leaves the class to PHP.
- `Uuid`, `Ulid` and their child classes when denormalizing. Rust calls `UidNormalizer`, which keeps its errors.
- Unions of `int`, `string`, `float` and `bool` when denormalizing. Rust keeps a value that has one of these types. PHP converts the others, and all of them in XML and CSV documents and with `filter_bool`.

Objects with 9 or 10 properties, among them a date, an enumeration, an author and two tags (lowest of 25 rounds, OPcache on the command line, µs):

| Case | PHP | Before | Extension |
| --- | ---: | ---: | ---: |
| Normalize 20 objects, `skip_null_values` by default | 539.0 | 568.7 | 28.9 |
| Normalize 20 objects, `circular_reference_handler` by default | 542.2 | 581.3 | 29.4 |
| Normalize 20 objects, `#[Context]` on a date | 588.6 | 370.0 | 34.5 |
| Denormalize one object, `skip_null_values` by default | 100.4 | 101.3 | 8.3 |
| Denormalize one object, `#[Context]` on a date | 108.0 | 68.2 | 9.7 |
| Denormalize one object with a `Uuid` | 107.3 | 67.3 | 9.4 |
| Denormalize one object with an `int\|string` | 103.9 | 66.2 | 8.6 |
| Denormalize an immutable object with a `Uuid` | 37.7 | 27.8 | 4.4 |

Rust also lists the allowed attributes once for each plan instead of once for each key. The second object of a class in a new normalizer, for which Rust prepares the plan, no longer costs more than in PHP. Denormalizing a list with warm metadata and a new normalizer for each call (µs):

| Objects | PHP | Before | Extension |
| ---: | ---: | ---: | ---: |
| 1 | 119 | 117 | 120 |
| 2 | 216 | 254 | 209 |
| 3 | 311 | 259 | 219 |
| 5 | 498 | 277 | 234 |
| 20 | 1,866 | 397 | 363 |

A random comparison of 180,000 sequences of calls, with these attributes, defaults, types and invalid values, found no difference in the results, errors, contexts and order of the calls. The [tests](tests/SerializerContextTest.php) run on both backends.

## Discriminator maps

Classes with `#[DiscriminatorMap]` used to leave the whole object to PHP. Rust now writes the type of each object, and reads the type to choose the class. It accepts abstract classes and interfaces, a default type, a type property declared in the class, several types for one class, groups and converted names.

A payment with 6 or 7 properties, among them a date (lowest of 25 rounds, OPcache on the command line, µs):

| Case | PHP | Before | Extension |
| --- | ---: | ---: | ---: |
| Normalize 20 payments | 225.3 | 231.7 | 13.3 |
| Normalize 20 objects with a payment | 327.3 | 243.5 | 17.3 |
| Normalize one payment | 11.0 | 11.3 | 0.9 |
| Denormalize 20 payments | 738.9 | 761.2 | 83.3 |
| Denormalize one payment | 35.9 | 36.7 | 3.8 |
| Denormalize an object with a payment | 54.4 | 40.6 | 5.2 |

PHP still handles a map inside another one when denormalizing, classes with two different type properties, custom resolvers and metadata factories, a key with the original name of a renamed type property, and missing, invalid or unknown types. These objects take the same time as before, except those whose type gives an abstract class or another map, which execute 1 to 6% more instructions.

PHP reads the first object of each map in a new normalizer. With a new normalizer for each call, 20 payments of one type take 111 µs instead of 629. Two or three small objects of different types take the same time as in PHP, but up to 8% more instructions. A new normalizer that writes a single object with one property still costs 7 to 12% more instructions than PHP, and nothing more from two properties or from the second object.

## Nested paths

One attribute such as `#[SerializedPath('[meta][views]')]` used to leave the whole object to PHP. Rust now writes the value at its path, and reads it from there. It accepts paths that share keys, numeric keys, groups, converted names, constructor parameters and values that are missing or invalid.

"Large" is an object of 10 properties, among them a date, an enumeration, an author, two tags and one path. "Small" has an integer property and a path (lowest of 15 rounds, OPcache on the command line, µs):

| Case | PHP | Before | Extension |
| --- | ---: | ---: | ---: |
| Normalize one large object | 31.6 | 20.7 | 1.9 |
| Normalize 20 large objects | 635.5 | 412.3 | 31.1 |
| Normalize 100 small objects | 672.0 | 695.4 | 24.3 |
| Normalize one object with 5 paths | 21.5 | 22.1 | 0.9 |
| Denormalize one large object | 109.4 | 67.0 | 8.5 |
| Denormalize 20 large objects | 2,245.7 | 1,379.5 | 185.1 |
| Denormalize 100 small objects | 1,458.7 | 1,404.6 | 132.0 |
| Denormalize one object with 5 paths | 38.2 | 35.3 | 2.0 |
| Denormalize a small object, invalid value at the path | 10.6 | 10.2 | 4.4 |

When a value is already at the path, or an object or a scalar is in the way, PHP writes this attribute or reports the error. The other attributes stay in Rust.

PHP still handles:

- paths with a property (`meta.views`) or an optional key (`[meta?]`);
- when denormalizing, a class with its own discriminator map, and a property with both a name and a path;
- when denormalizing, data with a scalar, null, an object or a reference in the middle of a path.

An input with a scalar in the middle of a path is always an error. It takes 3.1 µs instead of 2.9 in PHP (3.3 before). An object with a path such as `meta.views`, which is always an error, costs up to 0.7 µs more than in PHP. The first two objects of a class, read by a new normalizer, take 37.7 µs instead of 36.2 (40.5 before).

A random comparison of 200,000 sequences of calls with overlapping paths, groups, names, maps, objects and invalid data found the same results, errors and order of the calls. The [tests](tests/SerializedPathTest.php) run on both backends.

## Callbacks and default arguments

`ObjectNormalizer` keeps its plan when the context has `callbacks`. Rust calls `applyCallbacks()` only for the attributes that have one, with the same value, object or class, format and context as PHP. Every kind of callable works, including one that takes its argument by reference. `default_constructor_arguments` gives its value in place of a missing argument.

PHP handles the whole object in these cases:

- a callback that is not callable, so that PHP reports it;
- a callback whose name is another spelling of the attribute, such as `first_name` for `firstName`, when PHP writes a property;
- a callback for a property with [date options](#default-context-context-uids-and-unions) or that nothing can write;
- `callbacks` together with `filter_bool`.

A random comparison of 360,000 calls in both directions found the same results, errors, contexts and order of the calls. The [tests](tests/SerializerCallbacksTest.php) run on both backends.

## Nested objects

With `enable_max_depth`, Rust counts the attributes that have `#[MaxDepth]`. Parent classes with the same limit share a counter, as in PHP. An attribute that is too deep is not read. The contexts of other normalizers contain the same counters.

With `deep_object_to_populate`, Rust reads the current value of each typed attribute before it writes the new one. An object of exactly the expected class receives the values. PHP handles lazy objects, Doctrine proxies and other classes.

With `require_all_properties`, a missing argument that accepts null is an error.

PHP handles `max_depth_handler`, and the callbacks of a class with `#[MaxDepth]` or together with `deep_object_to_populate`.

Random comparisons of 600,000 calls for the last two options and 150,000 for the first one found the same results, errors, contexts and calls of getters. The [tests](tests/SerializerDepthTest.php) run on both backends.

## Limits

Rust handles the built-in metadata factories and name converters, and the `groups`, `skip_null_values`, `callbacks`, `default_constructor_arguments`, `enable_max_depth`, `deep_object_to_populate`, `require_all_properties`, date and JSON options. It also accepts the [date options of an attribute](#default-context-context-uids-and-unions). PHP keeps the callbacks of the default context, `max_depth_handler`, [some nested paths](#nested-paths), the other options of `#[Context]`, custom class resolvers and any unknown option. Other normalizers receive the same context as before.

A plan stays valid for the life of the normalizer. Changing the metadata of a class after its first normalization has no effect on the plan.

[Denormalization](src/serializer/denormalize.rs) checks all the values of an object before it creates anything. It handles constructor parameters, and scalar, array, date, enumeration, UID and nested object types that match or that [text can be converted to](#forms-query-strings-xml-and-csv), as well as arrays of dates, enumerations and objects. PHP builds the other objects from the start: variadic constructors, default values that are objects other than enumeration cases, missing arguments without error collection, unions with a class or an array, collection classes, and nested arrays of objects. A single value that is invalid or needs an unusual conversion [goes to PHP alone](#error-collection). [CSV](#csv-documents) and [XML documents](#xml-documents) have their own code. Setters still go through `setAttributeValue()`.

An immutable object with seven constructor parameters, one of them an object, takes 47.4 microseconds in PHP and 5.6 with Rust (200 objects, lowest of 25 rounds).

An order with ten line objects takes 155 microseconds in PHP and 16 with Rust (50 orders, lowest of 30 rounds).

In a FrameworkBundle kernel with its default normalizers, a request that reads a JSON list of 100 such objects and returns it takes 7.1 ms in PHP and 1.1 ms with the extension (lowest of 60 requests). The two responses are identical.

The figures above describe a process that keeps its plans, as in a worker. PHP-FPM starts each request without them, so PHP handles the first object of each class and Rust the next ones. These are the first calls of a new process with the same kernel and an OPcache file cache (median of 25 processes, µs):

| Objects | `denormalize()` PHP | Extension | `normalize()` PHP | Extension |
| ---: | ---: | ---: | ---: | ---: |
| 1 | 2,248 | 2,269 | 598 | 569 |
| 3 | 2,490 | 2,588 | 633 | 533 |
| 10 | 2,937 | 2,584 | 776 | 547 |
| 30 | 3,939 | 2,764 | 1,069 | 604 |
| 100 | 7,656 | 3,294 | 2,234 | 823 |

For fewer than about ten objects in a new process, `denormalize()` gains nothing and can lose up to 4%.

Random comparisons found no difference with PHP: 65,000 sequences for normalization and 72,000 for denormalization, constructors included. Rust handled about 30% of the root objects in the first and 1 to 3% in the second, since most of the generated classes and options are unusual. A separate comparison of 45,000 sequences on arrays of objects found no difference either, with 30% of the root objects handled by Rust. The [tests](tests/NormalizationPlanTest.php) run on both backends.

## Error collection

`#[MapRequestPayload]` always sets `collect_denormalization_errors`. Rust builds the objects of such a call. It gives each invalid value to `validateAndDenormalize()` or `denormalizeParameter()`, which report the error, and continues with the next one. PHP used to build the whole object again. An error raised by a setter, a nested object or a constructor goes to the list with the same path and message as before. Rust also accepts `disable_type_enforcement`, `allow_extra_attributes` and `collect_extra_attributes_errors`.

These are complete `HttpKernel::handle()` calls with a JSON order in a `#[MapRequestPayload]` argument (lowest of 400 calls in one process, µs):

| Lines in the order | PHP | Before | Extension |
| ---: | ---: | ---: | ---: |
| 1 | 46.9 | 41.8 | 12.2 |
| 10 | 177.8 | 177.2 | 26.8 |
| 100 | 1,470.9 | 1,494.9 | 163.7 |

`deserialize()` of 100 objects with a date, three nested tags and an author:

| Option, in µs | PHP | Before | Extension |
| --- | ---: | ---: | ---: |
| `collect_denormalization_errors` | 8,697 | 8,708 | 2,055 |
| `disable_type_enforcement` | 8,651 | 8,758 | 2,015 |
| `allow_extra_attributes: false` | 9,281 | 9,340 | 2,056 |

A random comparison of 74,000 sequences with PHP, 64,000 of them with these options, found no difference in the objects, errors, messages, paths and order of the calls. The [tests](tests/DenormalizationErrorsTest.php) run on both backends. The first object of each class still goes to PHP, so a PHP-FPM request with a single object gains nothing.

`deserialize()` of an order whose constructor has an email, lines and a note, as `#[MapRequestPayload]` calls it (lowest of 11 rounds of 200 calls, without OPcache, µs):

| Order | PHP | Before | Extension |
| --- | ---: | ---: | ---: |
| Valid, 3 lines | 63.0 | 7.5 | 7.3 |
| Invalid email, 3 lines | 65.6 | 33.1 | 12.2 |
| One invalid line of 3 | 85.1 | 36.1 | 19.4 |
| Missing email, 3 lines | 122.3 | 48.6 | 24.2 |
| Three errors | 98.3 | 105.5 | 33.8 |
| One invalid line of 30 | 451.3 | 77.5 | 50.7 |
| 30 invalid lines | 1,355.3 | 1,167.1 | 520.1 |

An object of 8 properties with one invalid value takes 5.3 µs instead of 38.9 in PHP and 39.7 before. Without error collection, the exception takes 4.8 µs instead of 12.6. PHP then stops at the first invalid value. If more than about 32 values follow it, Rust leaves the object to PHP instead of preparing them, which costs 4% to 5% more processor instructions than PHP alone. A list of 1,000 integers whose last one is invalid takes 36 µs instead of 41 in PHP and 72 before.

A random comparison of 200,000 sequences with discriminator maps, invalid values and missing arguments found the same results, errors and order of the calls, with one exception. A `cache_key` given by the application, and used for several groups, can return the attributes in another order, or those of the current groups where PHP repeats the ones of the first call. The [tests](tests/InvalidValuesTest.php) of the values and [those of the maps](tests/DiscriminatorMapTest.php) run on both backends.

## Forms, query strings, XML and CSV

These sources contain text, so `"36"` must become an integer. Rust now converts integers, floats, booleans, empty values and arrays of them. It accepts `enable_type_conversion` and `filter_bool`, and a single XML element where a list is expected. PHP handles the unusual forms, such as numbers with spaces or exponents, and every error.

Complete `HttpKernel::handle()` calls (lowest of 3,000 calls in one process, µs):

| Argument | PHP | Extension |
| --- | ---: | ---: |
| `#[MapQueryString]`, 6 parameters | 36.4 | 7.4 |
| `#[MapRequestPayload]`, form of 7 fields | 73.6 | 12.8 |

`deserialize()` of 100 objects with 5 properties (lowest of 200 calls, µs):

| Source | PHP | Extension | Decoder alone, in PHP |
| --- | ---: | ---: | ---: |
| XML | 2,027.8 | 737.5 | 442.2 |
| CSV | 1,678.0 | 500.9 | 102.0 |

These values are older than the [CSV decoder in Rust](#csv-documents).

A random comparison of 2.4 million calls with difficult text found no difference with PHP. The [tests](tests/TextDenormalizationTest.php) run on both backends. As above, PHP handles the first object of each class.

## CSV documents

`CsvEncoder` writes and reads a whole document in [one call to Rust](src/serializer/csv.rs). The time of 1,000 rows with six columns, and of the same rows with an address and two tags (20th percentile of 200 calls, median of 7 alternating runs, µs):

| 1,000 rows | PHP | Extension |
| --- | ---: | ---: |
| Encode, simple columns | 745 | 184 |
| Decode, simple columns | 1,110 | 212 |
| Encode, nested values | 1,289 | 309 |
| Decode, nested values | 1,789 | 364 |

A document of one row also gains, from 1.3 to 0.9 µs to encode and from 1.4 to 0.8 µs to decode. Rust prepares nothing per class, so the first call of a process has this gain too.

PHP still handles:

- objects, resources and `NAN` in the data, and keys that hide a nested value;
- text that is not UTF-8, a carriage return without a line feed, and a system locale that is neither ASCII nor UTF-8 for other text;
- headers that are the parent of another header, or nested more than 128 levels;
- every invalid option and every error.

Rust finds this before it writes anything, and leaves the document to PHP. This costs up to 3% more in the measured cases. It also stops before the memory limit, so that PHP reports the error.

Random calls with difficult text and options gave the same results, errors and warnings as the original source: 320,000 with the final version, and about 2 million during its development, some with other locales and `precision` settings. The [tests](tests/CsvDocumentTest.php) run on both backends.

## XML documents

`XmlEncoder` builds a DOM tree to write a document, and walks one to read it. [Rust](src/serializer/xml.rs) writes and reads the usual documents directly. Lowest of three processes with 40 rounds each, µs:

| Document | PHP | Extension |
| --- | ---: | ---: |
| Encode 3 values | 3.7 | 0.5 |
| Decode 3 values | 18.5 | 0.8 |
| Encode 100 rows with an attribute, a section and nested values | 785 | 50 |
| Decode the same rows | 813 | 90 |
| Decode 500 elements with 4 attributes | 870 | 98 |
| Encode a text of 15,000 accented letters as references | 102 | 97 |

PHP and libxml still handle:

- names with a prefix or with other letters than ASCII ones, and namespaces;
- comments, processing instructions, document types, mixed content, and texts in several parts;
- encodings other than UTF-8, carriage returns, and control characters;
- formatted output, forced collections, custom section patterns, and the other `libxml` options;
- objects and `NAN` in the data, more than 128 levels, and every error.

Rust recognizes most of these cases first, and leaves the document to PHP before any effect. This costs 0.1 to 0.5 µs for a small document and up to 2% for the 100 rows above. A text with thousands of sections costs 6% more. A document whose error is in the middle is read up to there by Rust, then again by PHP.

A random comparison of 900,000 calls with difficult names, texts, options and broken documents found no difference in the results, errors and warnings. Rust handled about 20% of them, since most were unusual on purpose. It ran with libxml 2.9.13. The [tests](tests/XmlDocumentTest.php) run on both backends.
