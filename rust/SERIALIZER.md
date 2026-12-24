# Serializer in Rust

`ObjectNormalizer` computes the attributes, groups and output names of a class again for each object. [Rust](src/serializer.rs) now resolves them once per class, groups and normalizer, keeps the result on the normalizer, and applies it to the other objects.

| 200 objects with 7 attributes (µs per object) | PHP | Extension |
| --- | ---: | ---: |
| `Serializer::normalize()` | 15.8 | 3.2 |
| `Serializer::denormalize()` | 70.5 | 7.9 |

These are the lowest of 15 rounds on PHP 8.5.6 with CLI OPcache, macOS arm64. The objects contain an accessor pair, a nested object, an enumeration and a date.

Rust handles the built-in metadata factories and name converters, and the `groups`, `skip_null_values`, date and JSON options. PHP keeps callbacks, the maximum depth, nested paths, discriminator maps, attribute contexts, custom class resolvers and any unknown option. Other normalizers receive the same context as before.

A plan stays valid for the life of the normalizer. Changing the metadata of a class after its first normalization has no effect on the plan.

[Denormalization](src/serializer/denormalize.rs) checks all the values of an object before it creates anything. It handles classes whose constructor has no parameter, and scalar, array, date, enumeration and nested object types that already match. PHP builds the other objects from the start: constructor parameters, unions, type conversions, collections of objects, error collection, XML and CSV. Setters still go through `setAttributeValue()`.

Random comparisons found no difference with PHP: 65,000 sequences for normalization and 72,000 for denormalization. Rust handled about 30% of the root objects in the first and 6 to 14% in the second, since most of the generated classes and options are unusual. The [tests](tests/NormalizationPlanTest.php) run on both backends.
