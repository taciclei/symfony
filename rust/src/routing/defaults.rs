use ext_php_rs::ffi::{Bucket, IS_INDIRECT, IS_NULL, IS_REFERENCE, IS_UNDEF};
use ext_php_rs::types::{ZendHashTable, Zval};
use std::mem::MaybeUninit;

unsafe extern "C" {
    fn symfony_zend_route_capture(
        output: &mut MaybeUninit<Zval>,
        defaults: &Zval,
        entry: &Bucket,
        value: &Zval,
    ) -> bool;
}

#[unsafe(no_mangle)]
extern "C" fn symfony_route_single(entry: &Bucket) -> bool {
    !entry.key.is_null()
        && !entry.val.is_null()
        && !entry.val.is_reference()
        && !entry.val.is_indirect()
}

// A reference at the destination can change a later capture in PHP.
// No intermediate writes to the copy are visible when that happens.
#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_route_defaults(
    output: &mut MaybeUninit<Zval>,
    params: *const Bucket,
    count: u32,
    defaults: &Zval,
) -> bool {
    // SAFETY: The adapter provides the used region of a nonempty mixed array.
    let params = unsafe { std::slice::from_raw_parts(params, count as usize) };
    for entry in params {
        // SAFETY: Deleted buckets keep only the type tag initialized.
        let tag = unsafe { u32::from(entry.val.u1.v.type_) };
        if matches!(tag, IS_UNDEF | IS_NULL) || entry.key.is_null() {
            continue;
        }
        let value = match tag {
            IS_REFERENCE => {
                let value = entry.val.dereference();
                if value.is_null() {
                    continue;
                }
                if value.is_indirect() {
                    return false;
                }
                value
            }
            IS_INDIRECT => return false,
            _ => &entry.val,
        };
        // SAFETY: All inputs remain rooted until we finish. Zend separates
        // the defaults once and only updates slots in this private copy.
        if !unsafe { symfony_zend_route_capture(output, defaults, entry, value) } {
            return false;
        }
    }
    true
}

// The capture order determines the iteration order of request attributes.
// A user-supplied reference can change a later entry during the PHP merge.
fn attributes(
    defaults: &ZendHashTable,
    options: &ZendHashTable,
    name: &Zval,
    captures: &[Bucket],
) -> Option<Zval> {
    let mapping = options.get("mapping");
    if defaults.get("_route").is_some_and(Zval::is_reference)
        || (mapping.is_some()
            && defaults
                .get("_route_mapping")
                .is_some_and(Zval::is_reference))
    {
        return None;
    }
    let mut output = defaults.to_owned();
    let canonical = defaults
        .get("_canonical_route")
        .map(Zval::dereference)
        .filter(|v| !v.is_null());
    let name = if let Some(value) = canonical {
        output.remove("_canonical_route");
        value
    } else {
        name
    };
    for entry in captures {
        // SAFETY: Deleted buckets have only the type tag initialized.
        if unsafe { u32::from(entry.val.u1.v.type_) == IS_UNDEF } || entry.key.is_null() {
            continue;
        }
        // SAFETY: The input array owns this live string key throughout the call.
        let key = unsafe { &*entry.key };
        if key.as_bytes() == b"_route" || (mapping.is_some() && key.as_bytes() == b"_route_mapping")
        {
            return None;
        }
        let value = entry.val.dereference();
        if value.is_null() {
            continue;
        }
        if value.is_indirect() || output.get(key).is_some_and(Zval::is_reference) {
            return None;
        }
        output.insert(key, value.shallow_clone()).ok()?;
    }
    output.insert("_route", name.shallow_clone()).ok()?;
    if let Some(mapping) = mapping {
        let mapping = mapping.dereference();
        if !mapping.array()?.is_empty() {
            output
                .insert("_route_mapping", mapping.shallow_clone())
                .ok()?;
        }
    }
    let mut result = Zval::null();
    result.set_hashtable(output);
    Some(result)
}

#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_route_attributes(
    output: &mut MaybeUninit<Zval>,
    defaults: &ZendHashTable,
    options: &ZendHashTable,
    name: &Zval,
    entries: *const Bucket,
    used: u32,
) {
    let captures = if used == 0 {
        &[]
    } else {
        // SAFETY: Zend supplies exactly the used region of a mixed table.
        // Packed lists contain only numeric keys and pass a zero length.
        unsafe { std::slice::from_raw_parts(entries, used as usize) }
    };
    output.write(attributes(defaults, options, name, captures).unwrap_or_else(Zval::null));
}
