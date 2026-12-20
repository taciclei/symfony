use ext_php_rs::ffi::{Bucket, IS_LONG, IS_OBJECT};
use ext_php_rs::types::{ZendHashTable, Zval};

#[repr(u8)]
enum Import {
    Php,
    Share,
    Append,
    Merge,
    RemoveConflict,
}

unsafe extern "C" {
    fn symfony_zend_route_value_at(
        dest: *const ZendHashTable,
        key: *const Bucket,
        index: usize,
    ) -> *const Zval;
}

fn existing<'a>(table: &'a ZendHashTable, entry: &Bucket) -> Option<&'a Zval> {
    if table.is_empty() {
        return None;
    }
    // SAFETY: All maps are read-only and rooted during the scan. The result
    // borrows from the table. Looking up the original key never enters PHP.
    unsafe { symfony_zend_route_value_at(table, entry, 0).as_ref() }
}

fn plain_priority(table: &ZendHashTable, entry: &Bucket) -> bool {
    existing(table, entry).is_none_or(|value| {
        // SAFETY: Zend returns a live slot. References need the PHP loop.
        unsafe { u32::from(value.u1.v.type_) == IS_LONG }
    })
}

// The caller must be able to resume PHP before any observable update.
// Returning a plan keeps all Rust borrows out of the mutation phase.
#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_route_import(
    entries: *const Bucket,
    len: u32,
    dest: &ZendHashTable,
    other: &ZendHashTable,
    current: &ZendHashTable,
    incoming: &ZendHashTable,
    fresh: bool,
    shared: bool,
    other_shared: bool,
) -> Import {
    // SAFETY: Zend checked that this is a dense, nonempty mixed array.
    let entries = unsafe { std::slice::from_raw_parts(entries, len as usize) };
    let priorities = !current.is_empty() || !incoming.is_empty();
    let mut merge = priorities;
    let mut conflict = false;
    for entry in entries {
        // SAFETY: All buckets are initialized. Check the original type tag
        // before reading the union so references stay observable in PHP.
        if entry.key.is_null() || unsafe { u32::from(entry.val.u1.v.type_) != IS_OBJECT } {
            return Import::Php;
        }
        if let Some(old) = existing(other, entry) {
            // Removing a route hidden by an alias (or the reverse) can run
            // user code. A second owner must retain the original table.
            // SAFETY: The lookup returned a live slot in a rooted array.
            if !other_shared || unsafe { u32::from(old.u1.v.type_) != IS_OBJECT } {
                return Import::Php;
            }
            conflict = true;
        }
        if priorities && (!plain_priority(current, entry) || !plain_priority(incoming, entry)) {
            return Import::Php;
        }
        if let Some(old) = existing(dest, entry) {
            // A snapshot keeps every old object alive through the merge.
            // Otherwise only a replacement by the same object is guaranteed
            // to survive, even when multiple keys name one object.
            // SAFETY: Both object tags are verified before comparing pointers.
            if unsafe {
                u32::from(old.u1.v.type_) != IS_OBJECT
                    || (!shared && old.value.obj != entry.val.value.obj)
            } {
                return Import::Php;
            }
            merge = true;
        }
    }
    if conflict {
        Import::RemoveConflict
    } else if fresh && current.is_empty() {
        // The route array already has its final order. Priorities can be
        // rebuilt independently, in the same order as the incoming keys.
        Import::Share
    } else if merge {
        Import::Merge
    } else {
        Import::Append
    }
}
