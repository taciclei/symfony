//! Only a missing key may be marked. PHP handles writes through an
//! existing reference, executes the callback and unsets the live guard.
use ext_php_rs::ffi::{
    GC_IMMUTABLE, IS_ARRAY_EX, IS_INTERNED_STRING_EX, IS_LONG, IS_STRING_EX, IS_TRUE,
    zend_array_dup, zend_hash_add_new,
};
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use ext_php_rs::zend::ExecutorGlobals;

use super::{Bindings, bindings, store};
use crate::dependency_injection::{
    locator_map::{map_value, new_map, zend_hash_index_add_new, zend_hash_real_init_packed},
    runtime_locators::numeric_key,
};
use crate::values::{builtin_function, visit_raw};

pub(super) enum Guard {
    Service,
    Factory,
}

// The caller checked the live property and the string argument. All
// borrows of the original table must end before the first write.
#[inline(always)]
pub(super) unsafe fn mark(slot: *mut Zval, id: &Zval, guard: Guard, selected: Zval) -> Zval {
    // SAFETY: Both adapters proved that this is the same plain loading
    // array with an absent key. As in SEPARATE_ARRAY, duplicate a shared
    // map before releasing its counted reference. Never decrement a
    // persistent immutable array. Keep the property's extra flags intact.
    let (name, map) = unsafe {
        let original = (*slot).value.arr;
        if (*original).gc.refcount > 1 {
            (*slot).value.arr = zend_array_dup(original);
            (*slot).u1.type_info = IS_ARRAY_EX;
            if (*original).gc.u.type_info & GC_IMMUTABLE == 0 {
                (*original).gc.refcount -= 1;
            }
        }
        (id.value.str_, (*slot).value.arr)
    };
    let mut value = match guard {
        Guard::Factory => id.shallow_clone(),
        Guard::Service => {
            let mut active = Zval::new();
            active.u1.type_info = IS_TRUE;
            active
        }
    };
    // SAFETY: The argument roots the name. Borrow it only for numeric
    // parsing. Zend may retain the raw key on insertion and takes over
    // the marker's reference on success.
    let written = unsafe {
        match numeric_key(&*name) {
            Some(index) => zend_hash_index_add_new(map, index, &mut value),
            None => zend_hash_add_new(map, name, &mut value),
        }
    };
    if written.is_null() {
        return Zval::new();
    }
    std::mem::forget(value);
    selected
}

#[cold]
fn builtins() -> bool {
    ExecutorGlobals::get().class_table().is_some_and(|classes| {
        classes.get(r"symfony\component\dependencyinjection\exception\servicecircularreferenceexception").is_some()
    }) && builtin_function(
        r"symfony\component\dependencyinjection\array_keys",
        "array_keys",
    ) && builtin_function(
        r"symfony\component\dependencyinjection\array_merge",
        "array_merge",
    )
}

// A raw bucket key can be retained without turning its mutable reference
// count into a shared Rust reference. The loading map owns the original.
#[inline(always)]
pub(crate) unsafe fn retained_key(name: *mut ZendStr, index: u64) -> Zval {
    if name.is_null() {
        let mut value = Zval::new();
        value.value.lval = index as i64;
        value.u1.type_info = IS_LONG;
        return value;
    }
    // SAFETY: The bucket holds a live string on this executor. As in
    // ZVAL_STR_COPY, interned names must never change their count.
    let kind = unsafe {
        if (*name).gc.u.type_info & GC_IMMUTABLE != 0 {
            IS_INTERNED_STRING_EX
        } else {
            (*name).gc.refcount += 1;
            IS_STRING_EX
        }
    };
    let mut value = Zval::new();
    value.value.str_ = name;
    value.u1.type_info = kind;
    value
}

#[inline(never)]
pub(super) unsafe fn cycle(loading: &ZendHashTable, id: &Zval) -> Option<Zval> {
    // SAFETY: The current executor owns these flags. Leave autoload and
    // first resolution of both unqualified functions to the PHP call site.
    if !unsafe { bindings().container_cycle_ready } {
        if builtins() {
            // SAFETY: The request hooks reset the container and locator independently.
            unsafe {
                store(Bindings {
                    container_cycle_ready: true,
                    ..bindings()
                })
            };
        }
        return None;
    }
    let mut path = new_map(loading.nNumOfElements.checked_add(1)?);
    // SAFETY: The new packed array has space for all live keys plus the
    // original id. visit_raw skips holes and cannot invoke PHP. Publish
    // the length only once the whole initialized prefix belongs to Zend.
    unsafe {
        zend_hash_real_init_packed(&mut *path);
        let slots = path.__bindgen_anon_1.arPacked;
        let mut used = 0_u32;
        visit_raw(loading, |name, index, _| {
            slots.add(used as usize).write(retained_key(name, index));
            used += 1;
            true
        });
        // A numeric identifier remains a string in the final [$id].
        slots.add(used as usize).write(id.shallow_clone());
        used += 1;
        path.nNumUsed = used;
        path.nNumOfElements = used;
        path.nNextFreeElement = i64::from(used);
        path.nInternalPointer = 0;
    }
    Some(map_value(path))
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::{mem::ManuallyDrop, ptr};

    #[test]
    fn cycle_retains_each_dynamic_key_and_never_writes_to_interned_names() {
        // SAFETY: The zeroed header describes an empty string. No Zend
        // allocation or destructor is used for this stack-only fixture.
        unsafe {
            let mut name: ZendStr = std::mem::zeroed();
            name.gc.refcount = 1;
            let first = ManuallyDrop::new(retained_key(&raw mut name, 0));
            let second = ManuallyDrop::new(retained_key(&raw mut name, 0));
            assert_eq!(3, name.gc.refcount);
            assert_eq!(IS_STRING_EX, first.u1.type_info);
            assert_eq!(second.value.str_, &raw mut name);
            name.gc.u.type_info = GC_IMMUTABLE;
            let interned = ManuallyDrop::new(retained_key(&raw mut name, 0));
            assert_eq!(3, name.gc.refcount);
            assert_eq!(IS_INTERNED_STRING_EX, interned.u1.type_info);
        }
    }

    #[test]
    fn cycle_restores_signed_array_keys() {
        for index in [i64::MIN, -1, 0, 1, i64::MAX] {
            // SAFETY: A null key denotes a numeric Zend bucket.
            unsafe {
                let value = ManuallyDrop::new(retained_key(ptr::null_mut(), index as u64));
                assert_eq!(IS_LONG, value.u1.type_info);
                assert_eq!(index, value.value.lval);
            }
        }
    }
}
