//! TagDecoratorPass keeps a DeepCloner snapshot per resource. A plain
//! Definition without nested identities can share its arrays until a write.

use crate::values::{dense_buckets, packed};
use ext_php_rs::types::{ZendHashTable, Zval};

#[derive(Clone, Copy, Debug, Eq, PartialEq)]
#[repr(i32)]
enum Mode {
    Missing = -1,
    Skip = 0,
    Deep = 1,
    Multiple = 2,
}

fn mode(targets: u32, behavior: Option<i64>) -> Mode {
    match (targets, behavior) {
        (0, Some(1)) => Mode::Missing,
        (0, Some(3)) => Mode::Skip,
        // Even an empty match can trigger serialization and its exceptions.
        (0 | 1, _) => Mode::Deep,
        _ => Mode::Multiple,
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_tag_decorator_mode(targets: u32, behavior: &Zval) -> i32 {
    mode(targets, behavior.dereference().long()) as i32
}

const DEFINITION: &str = r"Symfony\Component\DependencyInjection\Definition";

// Hydration can emit a diagnostic for a dynamic property. In that case
// each individual clone must still be hydrated.
fn declared(name: &[u8]) -> bool {
    matches!(
        name,
        b"class"
            | b"file"
            | b"factory"
            | b"shared"
            | b"deprecation"
            | b"properties"
            | b"calls"
            | b"instanceof"
            | b"autoconfigured"
            | b"configurator"
            | b"tags"
            | b"public"
            | b"synthetic"
            | b"abstract"
            | b"lazy"
            | b"decoratedService"
            | b"autowired"
            | b"changes"
            | b"bindings"
            | b"errors"
            | b"arguments"
            | b"innerServiceId"
            | b"decorationOnInvalid"
            | b"decorationPriority"
    )
}

fn single_definition(fields: u32, class: &[u8], objects: Option<i64>, root: Option<i64>) -> bool {
    fields == 4 && class == DEFINITION.as_bytes() && objects == Some(1) && root == Some(0)
}

// Bound both stack usage and repeated visits to shared subarrays. Any
// reference, hole, object or unfamiliar layout keeps the PHP cloner.
fn independent(value: &Zval, depth: u8, remaining: &mut u32) -> bool {
    if value.is_reference() {
        return false;
    }
    let Some(table) = value.array() else {
        return value.is_scalar() || value.is_null();
    };
    if depth == 0 || table.nNumUsed > *remaining {
        return false;
    }
    *remaining -= table.nNumUsed;
    if let Some(items) = packed(table) {
        items.iter().all(|v| independent(v, depth - 1, remaining))
    } else {
        dense_buckets(table).is_some_and(|entries| {
            entries
                .iter()
                .all(|b| independent(&b.val, depth - 1, remaining))
        })
    }
}

fn reusable(payload: &ZendHashTable) -> Option<bool> {
    // DeepCloner::toArray() uses a compact count for a single class with
    // no wakeups. Additional fields encode references, state or resolution.
    let class = payload.get("classes")?.zend_str()?.as_bytes();
    if !single_definition(
        payload.nNumOfElements,
        class,
        payload.get("objectMeta")?.long(),
        payload.get("prepared")?.long(),
    ) {
        return None;
    }
    let properties = payload.get("properties")?;
    if properties.array()?.nNumOfElements != 1 {
        return None;
    }
    let fields = properties.array()?.get(DEFINITION)?.array()?;
    if fields.nNumUsed > 24 {
        return None;
    }
    for field in dense_buckets(fields)? {
        // SAFETY: The immutable properties table owns each field name.
        let name = unsafe { field.key.as_ref() }?;
        if !declared(name.as_bytes()) {
            return None;
        }
    }
    let mut remaining = 512;
    Some(independent(properties, 16, &mut remaining))
}

#[unsafe(no_mangle)]
extern "C" fn symfony_tag_decorator_reusable(payload: &ZendHashTable) -> bool {
    reusable(payload).unwrap_or(false)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn missing_behavior_is_strict_and_null_still_builds_the_cloner() {
        for (behavior, expected) in [
            (Some(1), Mode::Missing),
            (Some(3), Mode::Skip),
            (Some(2), Mode::Deep),
            (None, Mode::Deep),
            (Some(0), Mode::Deep),
            (Some(-1), Mode::Deep),
        ] {
            assert_eq!(expected, mode(0, behavior));
            assert_eq!(Mode::Deep, mode(1, behavior));
            assert_eq!(Mode::Multiple, mode(2, behavior));
        }
    }

    #[test]
    fn unknown_properties_require_individual_hydration() {
        assert!(declared(b"decorationOnInvalid"));
        assert!(declared(b"tags"));
        assert!(!declared(b"Tags"));
        assert!(!declared(b"extra"));
    }

    #[test]
    fn only_one_plain_definition_can_supply_a_prototype() {
        assert!(single_definition(
            4,
            DEFINITION.as_bytes(),
            Some(1),
            Some(0)
        ));
        assert!(!single_definition(
            5,
            DEFINITION.as_bytes(),
            Some(1),
            Some(0)
        ));
        assert!(!single_definition(
            4,
            DEFINITION.as_bytes(),
            Some(2),
            Some(0)
        ));
        assert!(!single_definition(4, DEFINITION.as_bytes(), None, Some(0)));
        assert!(!single_definition(4, DEFINITION.as_bytes(), Some(1), None));
        assert!(!single_definition(4, b"Custom", Some(1), Some(0)));
    }
}
