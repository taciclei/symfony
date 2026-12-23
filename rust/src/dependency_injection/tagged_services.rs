//! Selection is valid only until a PHP hook, exception or class resolution
//! can change the next match. In that case discard the tentative result.

use super::{service_ids::Positions, symfony_zend_next_service_tags};
use crate::values::visit;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};

unsafe extern "C" {
    fn symfony_zend_keep_all_tags(roles: &mut Zval, kept: &mut Zval);
    fn symfony_zend_decorator_slot(roles: &mut Zval, key: &Zval) -> *mut Zval;
    fn symfony_zend_keep_decorator_tag(
        roles: &mut Zval,
        kept: &mut Zval,
        key: &Zval,
        slot: *mut Zval,
        capacity: u32,
    );
    fn symfony_zend_store_behavior_tag(out: &mut ZendHashTable, position: u32, name: &ZendStr);
    fn symfony_zend_exclude_tag(seen: &mut ZendHashTable, name: &ZendStr);
    fn symfony_zend_mark_tag(seen: &mut ZendHashTable, key: *const ZendStr, index: u64) -> bool;
    fn symfony_zend_append_tag(out: &mut Zval, position: u32, key: *const ZendStr, index: u64);
}

#[unsafe(no_mangle)]
extern "C" fn symfony_behavior_functions() -> bool {
    use crate::values::builtin_function;

    builtin_function(
        r"symfony\component\dependencyinjection\compiler\array_unique",
        "array_unique",
    ) && builtin_function(
        r"symfony\component\dependencyinjection\compiler\array_merge",
        "array_merge",
    )
}

// Small bundles can compare borrowed names without allocating a hash table.
#[derive(Default)]
struct ShortList<'a> {
    names: [Option<&'a [u8]>; 8],
}

impl<'a> ShortList<'a> {
    fn duplicate(&mut self, name: &'a [u8]) -> bool {
        for slot in &mut self.names {
            match *slot {
                Some(old) if old == name => return true,
                Some(_) => continue,
                None => {
                    *slot = Some(name);
                    break;
                }
            }
        }
        false
    }
}

// array_merge renumbers live integer keys before array_unique removes
// duplicates. A string key can overwrite an earlier value before comparison.
#[inline]
fn merge_behavior_tags<'a>(
    out: &mut ZendHashTable,
    inputs: [&'a ZendHashTable; 2],
    mut duplicate: impl FnMut(&'a ZendStr) -> bool,
) -> bool {
    let mut positions = Positions::default();
    inputs.into_iter().all(|tags| {
        visit(tags, |entry| {
            if entry.key.is_some() || !entry.value.is_string() {
                return false;
            }
            let Some(name) = entry.value.zend_str() else {
                return false;
            };
            if let Some(position) = positions.next(duplicate(name), false) {
                // SAFETY: Zend copies the string into a fresh, increasing slot.
                unsafe { symfony_zend_store_behavior_tag(out, position, name) };
            }
            true
        })
    })
}

#[unsafe(no_mangle)]
extern "C" fn symfony_behavior_tags(
    out: &mut ZendHashTable,
    existing: &ZendHashTable,
    added: &ZendHashTable,
    seen: &mut ZendHashTable,
) -> bool {
    let inputs = [existing, added];
    let mut short = ShortList::default();
    if existing.len() + added.len() <= short.names.len() {
        merge_behavior_tags(out, inputs, |name| short.duplicate(name.as_bytes()))
    } else {
        merge_behavior_tags(out, inputs, |name| {
            // SAFETY: Both input tables root their strings throughout this
            // callback-free scan. Even numeric-looking names stay strings.
            !unsafe { symfony_zend_mark_tag(seen, name, 0) }
        })
    }
}

// A map entirely retained in its existing order can be shared until a
// PHP write. A nonzero cursor or a deleted integer key may be observable.
fn shareable_tags<T: Eq>(
    keys: impl Iterator<Item = Option<T>>,
    mut names: impl Iterator<Item = Option<T>>,
) -> bool {
    for key in keys {
        let Some(key) = key else { return false };
        if names.next() != Some(Some(key)) {
            return false;
        }
    }
    // A later invalid name must still reach PHP even after every hit.
    names.all(|key| key.is_some())
}

fn keep_all(tags: &ZendHashTable, names: &ZendHashTable) -> bool {
    if tags.len() > names.len() || tags.nInternalPointer != 0 || tags.nNextFreeElement != i64::MIN {
        return false;
    }
    let Some(entries) = crate::values::dense_buckets(tags) else {
        return false;
    };
    let Some(order) = crate::values::packed(names) else {
        return false;
    };
    let keys = entries.iter().map(|bucket| {
        // isset skips nulls. A reference needs PHP's read by value.
        if bucket.val.is_null() || bucket.val.is_reference() || bucket.val.is_indirect() {
            return None;
        }
        // SAFETY: The immutable tag map roots all its live string keys.
        unsafe { bucket.key.as_ref() }.map(ZendStr::as_bytes)
    });
    let order = order.iter().map(|name| {
        if !name.is_string() {
            return None;
        }
        name.zend_str().map(ZendStr::as_bytes)
    });
    shareable_tags(keys, order)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_decorator_transfer(
    roles: &mut Zval,
    kept: &mut Zval,
    names: &ZendHashTable,
    capacity: u32,
) -> bool {
    if capacity != 0 && roles.array().is_some_and(|tags| keep_all(tags, names)) {
        // SAFETY: Both zvals are private to this call. Zend moves the
        // complete map without retaining any of its entries in Rust.
        unsafe { symfony_zend_keep_all_tags(roles, kept) };
        return true;
    }
    // Read the keep list in order. Each removal also excludes subsequent
    // occurrences of the same name, including its integer-string alias.
    visit(names, |entry| {
        let key = entry.value;
        if !key.is_string() && !key.is_long() {
            return false;
        }
        if capacity == 0 {
            return true;
        }
        // SAFETY: Zend performs PHP key conversion on a string or integer.
        // Nothing calls PHP or modifies roles during the lookup.
        let slot = unsafe { symfony_zend_decorator_slot(roles, key) };
        // SAFETY: The working array roots this slot until the move below.
        let Some(value) = (unsafe { slot.as_ref() }) else {
            return true;
        };
        if value.is_reference() || value.is_indirect() {
            return false;
        }
        if !value.is_null() {
            // SAFETY: The slot was just found in roles. Zend separates
            // the source before the first write and owns both arrays.
            unsafe { symfony_zend_keep_decorator_tag(roles, kept, key, slot, capacity) };
        }
        true
    })
}

// Seed the same set with previously queried names. In the unused list
// a query and an earlier occurrence both suppress the current key.
#[unsafe(no_mangle)]
extern "C" fn symfony_service_tag_names(
    out: &mut Zval,
    definitions: &ZendHashTable,
    used: Option<&ZendHashTable>,
    seen: &mut ZendHashTable,
    mut remaining: u32,
) -> bool {
    if let Some(queries) = used
        && !visit(queries, |entry| {
            let Some(name) = entry.value.zend_str() else {
                return false;
            };
            // SAFETY: The live query owns the string. Zend normalizes
            // integer names as it would when adding a PHP array key.
            unsafe { symfony_zend_exclude_tag(seen, name) };
            true
        })
    {
        return false;
    }

    let mut slot = 0;
    let mut positions = Positions::default();
    while slot < definitions.nNumUsed as usize {
        // SAFETY: The builder roots every tag map. The reader skips holes
        // and empty maps and stops before any callback or lazy object.
        let tags = unsafe { symfony_zend_next_service_tags(definitions, &mut slot).as_ref() };
        let Some(tags) = tags else {
            return slot == definitions.nNumUsed as usize;
        };
        // Reusing a definition can overflow array_merge's size limit even
        // when only a single distinct key would survive.
        let Some(left) = remaining.checked_sub(tags.nNumOfElements) else {
            return false;
        };
        remaining = left;
        visit(tags, |entry| {
            let key = entry.key.map_or(std::ptr::null(), std::ptr::from_ref);
            // SAFETY: Both destinations are fresh. Zend retains each
            // inserted key and never touches the attribute values.
            let fresh = unsafe { symfony_zend_mark_tag(seen, key, entry.index) };
            if let Some(position) = positions.next(!fresh, used.is_some()) {
                // SAFETY: A null key denotes a PHP integer, including negative indices.
                unsafe { symfony_zend_append_tag(out, position, key, entry.index) };
            }
            true
        });
        slot += 1;
    }
    true
}

#[derive(Debug, PartialEq, Eq)]
pub(super) enum Decision {
    Include,
    Skip,
    Defer,
}

#[inline]
pub(super) fn select<'a>(
    resources: bool,
    excluded: bool,
    reject_abstract: bool,
    concrete: impl FnOnce() -> bool,
    class: impl FnOnce() -> Option<&'a [u8]>,
) -> Decision {
    use Decision::*;
    if !resources && excluded {
        return Skip;
    }
    if resources != excluded || (reject_abstract && !concrete()) {
        return Defer;
    }
    if resources {
        match class() {
            None | Some(b"" | b"0") => return Defer,
            Some(name) if name.contains(&b'%') => return Defer,
            _ => {}
        }
    }
    Include
}

#[cfg(test)]
mod tests {
    use super::{Decision::*, select};

    #[test]
    fn sharing_requires_the_same_order_and_valid_trailing_names() {
        let keys = [Some("proxy"), Some("logger")];
        let share =
            |order: &[Option<&str>]| super::shareable_tags(keys.into_iter(), order.iter().copied());
        assert!(share(&keys));
        assert!(share(&[Some("proxy"), Some("logger"), Some("proxy")]));
        assert!(!share(&[Some("logger"), Some("proxy")]));
        assert!(!share(&[Some("proxy")]));
        assert!(!share(&[Some("proxy"), Some("logger"), None]));
        assert!(!super::shareable_tags(
            [Some("proxy"), None].into_iter(),
            keys.into_iter()
        ));
    }

    #[test]
    fn a_duplicate_across_bundles_still_consumes_a_position() {
        let mut names = super::ShortList::default();
        let mut positions = super::Positions::default();
        let mut keep = |name| positions.next(names.duplicate(name), false);
        assert_eq!(keep(b"1"), Some(0));
        assert_eq!(keep(b"01"), Some(1));
        assert_eq!(keep(b"1"), None);
        assert_eq!(keep(b"01"), None);
        assert_eq!(keep(b"1\0"), Some(4));
    }

    #[test]
    fn services_check_exclusion_before_abstractness_and_never_need_a_class() {
        assert_eq!(select(false, true, true, || panic!(), || panic!()), Skip);
        assert_eq!(select(false, false, true, || false, || panic!()), Defer);
        assert_eq!(
            select(false, false, false, || panic!(), || panic!()),
            Include
        );
    }

    #[test]
    fn resources_need_a_marker_and_may_need_reflection() {
        assert_eq!(select(true, false, false, || panic!(), || panic!()), Defer);
        assert_eq!(select(true, true, true, || false, || panic!()), Defer);
        assert_eq!(
            select(true, true, false, || panic!(), || Some(b"Model")),
            Include
        );
    }

    #[test]
    fn only_nonempty_literal_resource_classes_are_ready() {
        let resource = |name: Option<&[u8]>| select(true, true, true, || true, || name);
        for name in [
            None,
            Some(b"".as_slice()),
            Some(b"0"),
            Some(b"%%"),
            Some(b"App\\%type%"),
        ] {
            assert_eq!(resource(name), Defer);
        }
        for name in [b"00".as_slice(), b"App\\Class\xff", b"Model\0"] {
            assert_eq!(resource(Some(name)), Include);
        }
    }
}
