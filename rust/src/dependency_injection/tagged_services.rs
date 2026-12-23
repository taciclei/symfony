//! Selection is valid only until a PHP hook, exception or class resolution
//! can change the next match. In that case discard the tentative result.

use super::{service_ids::Positions, symfony_zend_next_service_tags};
use crate::values::visit;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};

unsafe extern "C" {
    fn symfony_zend_exclude_tag(seen: &mut ZendHashTable, name: &ZendStr);
    fn symfony_zend_mark_tag(seen: &mut ZendHashTable, key: *const ZendStr, index: u64) -> bool;
    fn symfony_zend_append_tag(out: &mut Zval, position: u32, key: *const ZendStr, index: u64);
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
