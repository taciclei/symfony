# ObjectMapper in Rust

An API that maps its entities to output objects calls `ObjectMapper::map()` for each element of a list. [Rust](src/object_mapper.rs) now copies the properties that no attribute configures, or that an attribute only renames:

- it reads public properties, and those behind a getter that only returns them, such as `return $this->name;`, when PropertyAccessor has already chosen this getter;
- it reads the arguments of the constructor of the new object in the same way;
- it assigns public properties when the value already has the declared type;
- it does the assignment of the setters that only store their argument, such as `$this->name = $name; return $this;`, when PropertyAccessor has already chosen them.

ObjectMapper still computes and caches its metadata, creates the objects and calls their constructors.

When a first mapping has shown that a source class and a target class need nothing else, the next ones take a single call, which creates the object and copies all its properties. This applies when `map()` receives the target class, and this class has no constructor or destructor. A pair goes back to the normal path once a value needs PHP.

## What PHP keeps

- Properties with a condition, a transformation or several `#[Map]` attributes, and values that are objects, since they may have a mapping of their own. Rust continues with the next properties.
- Getters with other code, magic methods, property hooks, lazy objects and custom property accessors.
- Setters with other code, adders and removers, conversions between types, and former values that are objects or nonempty arrays, since releasing these can run a destructor.
- Objects with one or two properties, for which a call would not pay off.

The result, the order of the calls and the errors do not change.

## Checks

The [added tests](tests/ObjectMapperCopyTest.php) run on both backends. A local random comparison ran 1,000,000 mappings between generated classes, with attributes, getters, constructors, hooks, setters, references and uninitialized properties. It found no difference with the original class in objects, errors and calls. The suite of ObjectMapper gives the same results with and without the extension.

## Measurements

Medians from the [performance report](PERFORMANCE.md#object-mapper-calls), on an Apple silicon machine with PHP 8.5.6:

| Mapping, in µs | PHP | Extension |
| --- | ---: | ---: |
| 8 getters to public properties | 10.36 | 2.38 |
| 8 getters to a constructor | 17.88 | 4.20 |
| 8 public properties to public properties | 4.07 | 1.53 |
| The same, into an existing object | 3.96 | 1.50 |
| 5 public properties to setters | 5.06 | 2.33 |
| 5 public properties, 2 of them renamed | 3.10 | 1.68 |
| List of 100 objects with 8 getters | 1,022 | 235 |

The port also stores the values without a small array for each property, which saves up to 23% without the extension.
