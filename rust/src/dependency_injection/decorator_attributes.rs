//! Attribute selection for AutowireAsDecoratorPass. PHP retains the
//! reflection objects and creates each decorator at the original call site.

use crate::values::builtin_function;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};

#[unsafe(no_mangle)]
extern "C" fn symfony_decorator_candidate(wired: bool, tags: &ZendHashTable) -> bool {
    // This pass also accepts abstract services and excluded resources.
    wired
        && tags
            .get("container.ignore_attributes")
            .is_none_or(|v| v.dereference().is_null())
}

const SERVICE: &[u8] = br"symfony\component\dependencyinjection\attribute\asdecorator";
const TAG: &[u8] = br"symfony\component\dependencyinjection\attribute\astagdecorator";

#[derive(Clone, Copy, Debug, Eq, PartialEq)]
enum Group {
    Empty,
    Services,
    Tags,
    Mixed { tag: usize },
}

/// The tag is non-repeatable. Its position splits a mixed list without
/// disturbing service order. PHP handles repeated tags and unknown names,
/// including subclasses whose lookup may trigger an autoloader.
fn group<'a>(names: impl Iterator<Item = &'a [u8]>) -> Option<Group> {
    let mut result = Group::Empty;
    for (index, name) in names.enumerate() {
        result = match (result, name) {
            (Group::Empty | Group::Services, SERVICE) => Group::Services,
            (Group::Empty, TAG) => Group::Tags,
            (Group::Tags, SERVICE) => Group::Mixed { tag: 0 },
            (Group::Services, TAG) => Group::Mixed { tag: index },
            (Group::Mixed { tag }, SERVICE) => Group::Mixed { tag },
            _ => return None,
        };
    }
    Some(result)
}

#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_decorator_attributes(
    names: *const *const ZendStr,
    count: usize,
) -> i32 {
    // SAFETY: The adapter passes a stack array with count initialized entries.
    let names = unsafe { std::slice::from_raw_parts(names, count) };
    let names = names.iter().map(|name| {
        // SAFETY: Each lowercase attribute name belongs to a linked class.
        unsafe { name.as_ref() }.map_or(&[][..], |name| name.as_bytes())
    });
    match group(names) {
        None => -1,
        Some(Group::Empty) => 0,
        Some(Group::Services) => 1,
        Some(Group::Tags) => 2,
        Some(Group::Mixed { tag }) => 3 + tag as i32,
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_decorator_filter_builtin() -> bool {
    builtin_function(
        r"symfony\component\dependencyinjection\compiler\array_filter",
        "array_filter",
    )
}

#[unsafe(no_mangle)]
extern "C" fn symfony_decorator_constraints(out: &mut Zval, within: &Zval, around: &Zval) -> bool {
    let mut constraints = None;
    for (key, value) in [("within", within), ("around", around)] {
        let value = value.dereference();
        if value.is_null() || value.array().is_some_and(|list| list.is_empty()) {
            continue;
        }
        if !value.is_string() && !value.is_array() {
            return false;
        }
        let table = constraints.get_or_insert_with(|| ZendHashTable::with_capacity(4));
        // SAFETY: Zend copies the array with its original keys, or wraps a
        // string (including "" or "0") in a new one-element list.
        unsafe { symfony_zend_constraint(table, key.as_ptr(), key.len(), value) };
    }
    if let Some(table) = constraints {
        out.set_hashtable(table);
    }
    true
}

unsafe extern "C" {
    fn symfony_zend_constraint(table: &mut ZendHashTable, key: *const u8, len: usize, value: &Zval);
}

#[cfg(test)]
mod tests {
    use super::{Group, SERVICE, TAG, group};

    #[test]
    fn homogeneous_lists_keep_every_occurrence() {
        assert_eq!(Some(Group::Empty), group([].into_iter()));
        assert_eq!(Some(Group::Services), group([SERVICE, SERVICE].into_iter()));
        assert_eq!(Some(Group::Tags), group([TAG].into_iter()));
    }

    #[test]
    fn preserve_filter_order_and_subclass_resolution() {
        assert_eq!(
            Some(Group::Mixed { tag: 0 }),
            group([TAG, SERVICE].into_iter())
        );
        assert_eq!(
            Some(Group::Mixed { tag: 1 }),
            group([SERVICE, TAG, SERVICE].into_iter())
        );
        for pair in [[TAG, b"custom"], [b"custom", SERVICE], [TAG, TAG]] {
            assert_eq!(None, group(pair.into_iter()));
        }
    }
}
