use super::requirement::needs_stripping;
use ext_php_rs::ffi::{Bucket, IS_ARRAY, IS_INDIRECT, IS_OBJECT, IS_REFERENCE, IS_RESOURCE};
use ext_php_rs::types::{ZendHashTable, Zval};
use std::ffi::c_void;

unsafe extern "C" {
    fn symfony_zend_route_value_at(
        dest: *const ZendHashTable,
        key: *const Bucket,
        index: usize,
    ) -> *const Zval;
}

#[repr(u8)]
enum Write {
    Php,
    Assign,
    Share,
    Normalize,
}

// A PHP foreach rebuilds the numeric append position. A dense source can
// still remember a deleted key, even when only string keys remain.
fn fresh_index(packed: bool, len: u32, next: isize) -> bool {
    if packed {
        next == len as isize
    } else {
        next == isize::MIN
    }
}

#[inline]
fn writable(z: &Zval, input: &Zval) -> bool {
    // SAFETY: Both values are initialized. The input roots an identical
    // array or object until after the ordered writes have completed.
    match unsafe { u32::from(z.u1.v.type_) } {
        // SAFETY: Both tags identify arrays before we compare their pointers.
        IS_ARRAY => input.is_array() && unsafe { z.value.arr == input.value.arr },
        // SAFETY: Both tags identify objects before we compare their pointers.
        IS_OBJECT => input.is_object() && unsafe { z.value.obj == input.value.obj },
        IS_REFERENCE | IS_RESOURCE | IS_INDIRECT => false,
        _ => true,
    }
}

// A single occupied slot in an unshared array can be replaced in place.
// No second hash lookup is needed after the compatibility checks.
#[unsafe(no_mangle)]
extern "C" fn symfony_route_replace_value(old: &Zval, input: &Zval, retained_array: bool) -> bool {
    // Only one slot will change. Another owner keeps a replaced array
    // and its elements alive for the duration of this write.
    !input.is_reference() && !input.is_indirect() && (retained_array || writable(old, input))
}

// Check the entire update before writing. A reference assignment or the
// last release of a replaced value can change subsequent PHP iterations.
#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_route_values(
    src: *const c_void,
    len: u32,
    packed: bool,
    dest: *const ZendHashTable,
    pristine: bool,
    next: isize,
    sites: i64,
) -> Write {
    let mut normalize = false;
    let mut share = pristine && fresh_index(packed, len, next);
    for i in 0..len as usize {
        let (value, bucket) = if packed {
            // SAFETY: Zend supplies exactly len occupied slots with no holes.
            (unsafe { &*src.cast::<Zval>().add(i) }, std::ptr::null())
        } else {
            // SAFETY: Mixed tables use Bucket storage for those same slots.
            let item = unsafe { &*src.cast::<Bucket>().add(i) };
            share &= !item.key.is_null();
            (&item.val, std::ptr::from_ref(item))
        };
        if value.is_reference() || value.is_indirect() {
            return Write::Php;
        }
        if sites >= 0 {
            let Some(strip) = value
                .zend_str()
                .and_then(|s| needs_stripping(s.as_bytes(), sites))
            else {
                // Stringable objects and scalar conversions can reenter PHP.
                return Write::Php;
            };
            normalize |= strip;
        }
        if !dest.is_null() {
            // SAFETY: Both arrays stay rooted and unchanged throughout this
            // scan. Only Zend looks up a slot, without calling PHP.
            let old = unsafe { symfony_zend_route_value_at(dest, bucket, i).as_ref() };
            if old.is_some_and(|v| !writable(v, value)) {
                return Write::Php;
            }
        }
    }
    if normalize {
        Write::Normalize
    } else if share {
        Write::Share
    } else {
        Write::Assign
    }
}

#[cfg(test)]
mod tests {
    use super::fresh_index;

    #[test]
    fn packed_values_must_append_immediately_after_the_last_slot() {
        assert!(fresh_index(true, 3, 3));
        assert!(!fresh_index(true, 3, 4));
        assert!(!fresh_index(true, 3, isize::MAX));
    }

    #[test]
    fn named_values_must_have_no_previous_numeric_key() {
        assert!(fresh_index(false, 2, isize::MIN));
        assert!(!fresh_index(false, 2, -1));
        assert!(!fresh_index(false, 2, 0));
        assert!(!fresh_index(false, 2, 40));
    }
}
