//! An invocation is valid only until the first callback. The VM owns the
//! factory and copies its three arguments before entering the user function.
use std::mem::ManuallyDrop;
use std::ptr;

use ext_php_rs::ffi::{
    ZEND_ACC_CALL_VIA_TRAMPOLINE, ZEND_ACC_CLOSURE, ZEND_ACC_DEPRECATED, ZEND_ACC_GENERATOR,
    ZEND_RESULT_CODE_SUCCESS, ZEND_USER_FUNCTION, zend_call_known_function, zend_class_entry,
    zend_function, zend_object,
};
use ext_php_rs::types::Zval;

unsafe extern "C" {
    static mut zend_ce_closure: *mut zend_class_entry;
}

pub(super) struct Call {
    target: *const Zval,
    function: *mut zend_function,
    receiver: *mut zend_object,
    scope: *mut zend_class_entry,
}

// Zend's QUICK_ARG_SHOULD_BE_SENT_BY_REF packs two bits per argument.
// The function kind occupies the first byte of the union.
fn compatible(kind: u32, flags: u32, quick: u32) -> bool {
    const MASK: u32 =
        ZEND_ACC_CLOSURE | ZEND_ACC_CALL_VIA_TRAMPOLINE | ZEND_ACC_DEPRECATED | ZEND_ACC_GENERATOR;
    let arguments = if cfg!(target_endian = "little") {
        quick >> 8
    } else {
        quick
    };
    kind == ZEND_USER_FUNCTION && flags & MASK == ZEND_ACC_CLOSURE && arguments & 0x3f == 0
}

impl Call {
    #[inline(always)]
    pub(super) fn bind(target: &Zval, factory: &Zval) -> Option<Self> {
        if !factory.is_object() {
            return None;
        }
        let mut call = Self {
            target,
            function: ptr::null_mut(),
            receiver: ptr::null_mut(),
            scope: ptr::null_mut(),
        };
        // SAFETY: The map or static slot roots this object. PHP initializes
        // zend_ce_closure at startup. Only its own handler may be resolved.
        unsafe {
            let object = factory.value.obj;
            if (*object).ce != zend_ce_closure {
                return None;
            }
            let resolve = (*(*object).handlers).get_closure?;
            if resolve(
                object,
                &raw mut call.scope,
                &raw mut call.function,
                &raw mut call.receiver,
                true,
            ) != ZEND_RESULT_CODE_SUCCESS
            {
                return None;
            }
            let function = call.function.as_ref()?;
            compatible(
                u32::from(function.type_),
                function.common.fn_flags,
                function.quick_arg_flags,
            )
            .then_some(call)
        }
    }

    // The factory and target must still be rooted by the selecting frame.
    pub(super) unsafe fn handler(&self) -> &zend_function {
        // SAFETY: bind validated the pointer and the caller has not yielded.
        unsafe { &*self.function }
    }

    #[inline(always)]
    pub(super) unsafe fn invoke(self, owner: *const Zval, mode: i64, result: *mut Zval) {
        let mut behavior = Zval::new();
        behavior.set_long(mode);
        // SAFETY: These are ZVAL_COPY_VALUE stack slots. Neither the
        // receiver nor the key transfers ownership. Zend copies both for
        // the new frame before a callback can release the original slots.
        unsafe {
            let mut args = ManuallyDrop::new([owner.read(), self.target.read(), behavior]);
            zend_call_known_function(
                self.function,
                self.receiver,
                self.scope,
                result,
                3,
                args.as_mut_ptr(),
                ptr::null_mut(),
            );
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use ext_php_rs::ffi::{ZEND_ACC_FAKE_CLOSURE, ZEND_INTERNAL_FUNCTION};

    #[test]
    fn require_by_value_arguments_only_for_the_three_supplied_slots() {
        let flags = ZEND_ACC_CLOSURE;
        let shift = if cfg!(target_endian = "little") { 8 } else { 0 };
        for bits in 0..=255 {
            assert_eq!(
                bits & 63 == 0,
                compatible(ZEND_USER_FUNCTION, flags, bits << shift)
            );
        }
        assert!(compatible(
            ZEND_USER_FUNCTION,
            flags | ZEND_ACC_FAKE_CLOSURE,
            0
        ));
        assert!(!compatible(ZEND_INTERNAL_FUNCTION, flags, 0));
        for extra in [
            ZEND_ACC_GENERATOR,
            ZEND_ACC_DEPRECATED,
            ZEND_ACC_CALL_VIA_TRAMPOLINE,
        ] {
            assert!(!compatible(ZEND_USER_FUNCTION, flags | extra, 0));
        }
    }
}
