use ext_php_rs::ffi::{Bucket, IS_INDIRECT, IS_NULL, IS_REFERENCE, IS_UNDEF};
use ext_php_rs::types::Zval;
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
