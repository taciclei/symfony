//! Keys and type markers shared by the generated and live service locators.
use crate::values::visit;
use std::{mem, ptr};

use ext_php_rs::boxed::ZBox;
use ext_php_rs::ffi::{
    _zend_new_array, IS_ARRAY_EX, IS_INTERNED_STRING_EX, zend_hash_add_new, zend_hash_index_update,
    zend_hash_next_index_insert, zend_string,
};
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};

unsafe extern "C" {
    pub(super) fn zend_hash_real_init_packed(map: *mut ZendHashTable);
    static zend_one_char_string: [*mut zend_string; 256];
    pub(super) fn zend_hash_index_add_new(
        map: *mut ZendHashTable,
        index: u64,
        value: *mut Zval,
    ) -> *mut Zval;
}

#[inline(always)]
pub(super) fn unknown() -> Zval {
    let mut result = Zval::new();
    // SAFETY: Zend interns every one-byte string at startup. The marker
    // needs neither an allocation nor a counted reference.
    result.value.str_ = unsafe { zend_one_char_string[usize::from(b'?')] };
    result.u1.type_info = IS_INTERNED_STRING_EX;
    result
}

#[inline(always)]
pub(super) fn new_map(count: u32) -> ZBox<ZendHashTable> {
    // SAFETY: Zend returns a new mutable array with a single owner.
    unsafe { ZBox::from_raw(_zend_new_array(count)) }
}

#[inline(always)]
pub(super) fn map_value(map: ZBox<ZendHashTable>) -> Zval {
    // This private map was freshly allocated by new_map, so transfer
    // its counted reference directly into a fresh array zval.
    let mut result = Zval::new();
    result.value.arr = map.into_raw();
    result.u1.type_info = IS_ARRAY_EX;
    result
}

#[derive(Clone, Copy)]
pub(super) enum Key<'a> {
    Name(&'a ZendStr),
    Index(u64),
    // Foreach assignments can normalize distinct keys to the same index.
    AssignedIndex(u64),
    Append,
}

// A new array owns each transferred value. The source still roots every
// string key. Every name stays unique. Only numeric assignments can
// overwrite an entry, which is still rooted by the original map.
#[inline(always)]
pub(super) fn insert(map: &mut ZendHashTable, key: Key<'_>, mut value: Zval) -> bool {
    // SAFETY: The table is private and the value is live. On success Zend
    // copies the slot without incrementing its reference count.
    let written = unsafe {
        match key {
            Key::Name(name) => zend_hash_add_new(map, ptr::from_ref(name).cast_mut(), &mut value),
            Key::Index(index) => zend_hash_index_add_new(map, index, &mut value),
            Key::AssignedIndex(index) => zend_hash_index_update(map, index, &mut value),
            Key::Append => zend_hash_next_index_insert(map, &mut value),
        }
    };
    if written.is_null() {
        return false;
    }
    mem::forget(value);
    true
}

// Both locators keep exactly the original keys. Publish the result only
// after every value is known, so PHP can still handle partial reflection.
#[inline]
pub(super) fn types(map: &ZendHashTable, describe: impl Fn(&Zval) -> Option<Zval>) -> Option<Zval> {
    let mut output = new_map(map.nNumOfElements);
    if let Some(buckets) = crate::values::dense_buckets(map) {
        for bucket in buckets {
            // SAFETY: The source map owns the keys throughout this read.
            let key = unsafe { bucket.key.as_ref() }.map_or(Key::Index(bucket.h), Key::Name);
            if !insert(&mut output, key, describe(&bucket.val)?) {
                return None;
            }
        }
    } else if !visit(map, |item| {
        let key = item.key.map_or(Key::Index(item.index), Key::Name);
        describe(item.value).is_some_and(|value| insert(&mut output, key, value))
    }) {
        return None;
    }
    Some(map_value(output))
}
