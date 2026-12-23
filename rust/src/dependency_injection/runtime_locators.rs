//! ContainerBuilder captures a locator's arguments by value. Each row
//! still invokes the builder on demand, even for literal arguments.
use super::{
    locator_map::{Key, insert, map_value, new_map, unknown},
    lookup::locator_reference,
};
use crate::values::{Entry, visit};
use ext_php_rs::ffi::IS_ARRAY_EX;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};

unsafe extern "C" {
    #[link_name = "_zend_new_array_0"]
    fn small_array() -> *mut ZendHashTable;
    fn zend_hash_real_init_packed(map: *mut ZendHashTable);
    #[link_name = "_zend_handle_numeric_str_ex"]
    fn numeric_index(bytes: *const u8, len: usize, index: *mut u64) -> bool;
}

enum Provided<'a> {
    Unknown,
    Typed(&'a Zval),
}

#[inline(always)]
fn provided(value: &Zval, expression: bool) -> Option<Provided<'_>> {
    if !value.is_object() {
        return Some(Provided::Unknown);
    }
    // An override of getType() may run PHP, so abandon the tentative
    // maps unless the expression can defer the object unchanged.
    if let Some(reference) = locator_reference(value) {
        return Some(reference.name.map_or(Provided::Unknown, Provided::Typed));
    }
    if !expression {
        return None;
    }
    let class = value.object()?.get_class_entry().name()?;
    super::expression_arguments::deferred(class).then_some(Provided::Unknown)
}

// Every argument becomes [value, null], including a literal. The second
// element tells Argument\ServiceLocator to defer resolution to the builder.
#[inline(always)]
fn pair(left: Zval, right: Zval) -> Zval {
    let mut result = Zval::new();
    // SAFETY: The fresh array has capacity for both values. Initialize
    // the packed slots before publishing their length, as in Zend's
    // ZEND_HASH_FILL_PACKED. Ownership moves into the two slots.
    unsafe {
        let array = small_array();
        zend_hash_real_init_packed(array);
        (*array)
            .__bindgen_anon_1
            .arPacked
            .cast::<[Zval; 2]>()
            .write([left, right]);
        (*array).nNumUsed = 2;
        (*array).nNumOfElements = 2;
        (*array).nNextFreeElement = 2;
        (*array).nInternalPointer = 0;
        result.value.arr = array;
        result.u1.type_info = IS_ARRAY_EX;
    }
    result
}

fn possible_index(bytes: &[u8]) -> bool {
    matches!(bytes, [b'0'..=b'9', ..] | [b'-', b'0'..=b'9', ..])
}

// The builder assigns foreach keys to a new PHP array, whereas array_map
// preserves keys exactly. Ask Zend to resolve a possible numeric name once
// for both maps, including overflow, negative numbers and leading zeroes.
fn assignment(key: Option<&ZendStr>, index: u64) -> Key<'_> {
    let Some(key) = key else {
        return Key::AssignedIndex(index);
    };
    numeric_key(key).map_or(Key::Name(key), Key::AssignedIndex)
}

#[inline(always)]
pub(super) fn numeric_key(key: &ZendStr) -> Option<u64> {
    let bytes = key.as_bytes();
    let mut normalized = 0;
    if possible_index(bytes)
        // SAFETY: The name is a live NUL-terminated Zend string. The prefix
        // check is the precondition for Zend's numeric parser.
        && unsafe { numeric_index(bytes.as_ptr(), bytes.len(), &mut normalized) }
    {
        Some(normalized)
    } else {
        None
    }
}

#[inline(always)]
fn row(
    entry: Entry<'_>,
    refs: &mut ZendHashTable,
    types: &mut ZendHashTable,
    expression: bool,
) -> bool {
    if entry.value.is_indirect() {
        return false;
    }
    // foreach by value detaches an outer reference and preserves references
    // nested inside a copied array.
    let value = entry.value.dereference();
    let name = match provided(value, expression) {
        Some(Provided::Unknown) => unknown(),
        Some(Provided::Typed(name)) => name.shallow_clone(),
        None => return false,
    };
    let key = assignment(entry.key, entry.index);
    insert(refs, key, pair(value.shallow_clone(), Zval::new())) && insert(types, key, name)
}

#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_runtime_locators(
    out: *mut Zval,
    source: &ZendHashTable,
    expression: bool,
) {
    let mut refs = new_map(source.nNumOfElements);
    let mut types = new_map(source.nNumOfElements);
    if !visit(source, |item| row(item, &mut refs, &mut types, expression)) {
        // Dropping both private arrays releases all copies. The caller
        // supplied null so PHP can retry the original traversal.
        return;
    }
    let result = pair(map_value(refs), map_value(types));
    // SAFETY: Both entry points provide a fresh, null return slot.
    unsafe { out.write(result) };
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn only_pass_valid_prefixes_to_zend() {
        for key in [
            "0",
            "00",
            "-0",
            "8\0foo",
            "99999999999999999999",
            "-9223372036854775808",
        ] {
            assert!(possible_index(key.as_bytes()));
        }
        for key in ["", "-", "--4", "+4", " 1", "id", "-\x007", "é"] {
            assert!(!possible_index(key.as_bytes()));
        }
    }
}
