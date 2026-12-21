use crate::values::builtin_function;
use ext_php_rs::ffi::{Bucket, zend_hash_str_find};
use ext_php_rs::flags::DataType;
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};

mod keys;

unsafe extern "C" {
    fn symfony_zend_reference_entries(
        array: *const ZendHashTable,
        mixed: *mut *const Bucket,
    ) -> *const Zval;
    fn symfony_zend_config_add(
        output: *mut ZendHashTable,
        key: *const ZendStr,
        index: u64,
        value: *const Zval,
    );
    fn symfony_zend_config_has(
        table: *const ZendHashTable,
        key: *const ZendStr,
        index: u64,
    ) -> bool;
    fn symfony_zend_header_insert(
        output: *mut ZendHashTable,
        key: *const u8,
        length: usize,
        value: *const Zval,
        as_list: bool,
    );
}

#[unsafe(no_mangle)]
extern "C" fn symfony_config_builtin(group: bool) -> bool {
    macro_rules! standard {
        ($name:literal) => {
            builtin_function(
                concat!(r"symfony\component\config\definition\", $name),
                $name,
            )
        };
    }
    if group {
        standard!("array_diff_key") && standard!("array_intersect_key")
    } else {
        standard!("str_contains") && standard!("str_replace")
    }
}

struct Entry<'a> {
    key: Option<&'a ZendStr>,
    index: u64,
    value: &'a Zval,
}

impl Entry<'_> {
    fn add(&self, out: &mut ZendHashTable) {
        // SAFETY: The source retains both key and value until Zend copies them.
        unsafe {
            symfony_zend_config_add(
                out,
                self.key.map_or(std::ptr::null(), std::ptr::from_ref),
                self.index,
                self.value.dereference(),
            )
        }
    }
    fn sibling(&self, children: &ZendHashTable) -> bool {
        // SAFETY: Only a lookup. All input arrays remain rooted.
        unsafe {
            symfony_zend_config_has(
                children,
                self.key.map_or(std::ptr::null(), std::ptr::from_ref),
                self.index,
            )
        }
    }
}

fn visit(source: &ZendHashTable, mut f: impl FnMut(Entry<'_>) -> bool) -> bool {
    let mut mixed = std::ptr::null();
    // SAFETY: The bridge supplies one storage layout for this live array.
    // Neither callback modifies it or calls application code.
    let packed = unsafe { symfony_zend_reference_entries(source, &mut mixed) };
    let holes = source.nNumUsed != source.nNumOfElements;
    for i in 0..source.nNumUsed as usize {
        // SAFETY: Each layout has nNumUsed slots. Inspect deleted entries
        // before borrowing any keys, since these may have been released.
        let entry = unsafe {
            if packed.is_null() {
                let bucket = &*mixed.add(i);
                if holes && matches!(bucket.val.get_type(), DataType::Undef) {
                    continue;
                }
                Entry {
                    key: bucket.key.as_ref(),
                    index: bucket.h,
                    value: &bucket.val,
                }
            } else {
                let value = &*packed.add(i);
                if holes && matches!(value.get_type(), DataType::Undef) {
                    continue;
                }
                Entry {
                    key: None,
                    index: i as u64,
                    value,
                }
            }
        };
        if !f(entry) {
            return false;
        }
    }
    true
}

fn insert(source: &ZendHashTable, out: &mut ZendHashTable, entry: &Entry<'_>, candidate: &[u8]) {
    // SAFETY: Zend borrows the candidate bytes only during these calls.
    // Lookup uses the original table, including keys whose value is null.
    unsafe {
        if zend_hash_str_find(source, candidate.as_ptr().cast(), candidate.len()).is_null() {
            symfony_zend_header_insert(
                out,
                candidate.as_ptr(),
                candidate.len(),
                entry.value.dereference(),
                false,
            );
        } else {
            entry.add(out);
        }
    }
}

// Return the last namespaced function site that PHP would have called.
// All ordinary names only need the first str_contains call.
#[unsafe(no_mangle)]
extern "C" fn symfony_config_keys(out: &mut ZendHashTable, source: &ZendHashTable) -> u8 {
    use keys::Site;
    let mut site = Site::Plain;
    let mut scratch = [0; 96];
    visit(source, |entry| {
        if let Some(name) = entry.key {
            let name = name.as_bytes();
            let kind = keys::classify(name);
            site = site.max(kind);
            if kind == Site::Replace {
                insert(source, out, &entry, &keys::replacement(name, &mut scratch));
                return true;
            }
        } else if (entry.index as i64) < 0 {
            site = Site::Replace;
            insert(
                source,
                out,
                &entry,
                keys::negative(entry.index as i64).as_bytes(),
            );
            return true;
        }
        entry.add(out);
        true
    });
    site as u8
}

// The wrapper is the first key of out. Build both subarrays in one visit.
#[unsafe(no_mangle)]
extern "C" fn symfony_config_group(
    out: &mut ZendHashTable,
    group: &mut ZendHashTable,
    source: &ZendHashTable,
    children: &ZendHashTable,
) -> bool {
    visit(source, |entry| {
        if entry.value.is_reference() {
            return false;
        }
        if entry.sibling(children) {
            entry.add(out);
        } else {
            entry.add(group);
        }
        true
    })
}

#[unsafe(no_mangle)]
extern "C" fn symfony_config_key_site(name: &ZendStr) -> u8 {
    keys::classify(name.as_bytes()) as u8
}
