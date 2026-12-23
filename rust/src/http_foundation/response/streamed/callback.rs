use std::ptr;

use crate::registry::{is_closure, pending_exception};
use ext_php_rs::exception::PhpResult;
use ext_php_rs::ffi::{
    ZEND_ACC_CALL_VIA_TRAMPOLINE, ZEND_ACC_CLOSURE, ZEND_ACC_DEPRECATED, ZEND_ACC_FAKE_CLOSURE,
    ZEND_ACC_GENERATOR, ZEND_RESULT_CODE_SUCCESS, ZEND_USER_FUNCTION, zend_call_known_function,
    zend_class_entry, zend_function, zend_object,
};
use ext_php_rs::types::Zval;

// A by-value slot roots the closure and its bound receiver for this traversal.
// Never cache the target of a reference. A callback can rebind it at any time.
pub(super) struct Callback<'a> {
    _closure: &'a Zval,
    function: *mut zend_function,
    receiver: *mut zend_object,
    scope: *mut zend_class_entry,
}

impl<'a> Callback<'a> {
    pub(super) fn bind(slot: &'a Zval) -> Option<Self> {
        if !slot.is_object() || !is_closure(slot) {
            return None;
        }
        let mut call = Self {
            _closure: slot,
            function: ptr::null_mut(),
            receiver: ptr::null_mut(),
            scope: ptr::null_mut(),
        };
        // SAFETY: The slot contains an actual, non-referenced Closure. Its
        // standard handler supplies the function, receiver and called scope.
        // Exclude trampolines and wrappers requiring per-call resolution.
        unsafe {
            let object = slot.value.obj;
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
            let common = &call.function.as_ref()?.common;
            stable_closure(u32::from(common.type_), common.fn_flags).then_some(call)
        }
    }

    pub(super) fn call<const N: usize>(&self, mut args: [Zval; N]) -> PhpResult {
        // SAFETY: The live closure owns this exact call target. The owned
        // arguments live through the synchronous Zend call. The writer
        // ignores the return value, so Zend releases it before returning.
        unsafe {
            zend_call_known_function(
                self.function,
                self.receiver,
                self.scope,
                ptr::null_mut(),
                N as u32,
                args.as_mut_ptr(),
                ptr::null_mut(),
            );
        }
        pending_exception()
    }
}

fn stable_closure(kind: u32, flags: u32) -> bool {
    let mask = ZEND_ACC_CLOSURE
        | ZEND_ACC_CALL_VIA_TRAMPOLINE
        | ZEND_ACC_FAKE_CLOSURE
        | ZEND_ACC_GENERATOR
        | ZEND_ACC_DEPRECATED;
    kind == ZEND_USER_FUNCTION && flags & mask == ZEND_ACC_CLOSURE
}

#[cfg(test)]
mod tests {
    use super::*;
    use ext_php_rs::ffi::{ZEND_ACC_STATIC, ZEND_INTERNAL_FUNCTION};

    #[test]
    fn only_regular_php_closures_can_keep_a_resolved_target() {
        let closure = ZEND_ACC_CLOSURE;
        assert!(stable_closure(ZEND_USER_FUNCTION, closure));
        assert!(stable_closure(
            ZEND_USER_FUNCTION,
            closure | ZEND_ACC_STATIC
        ));
        assert!(!stable_closure(ZEND_INTERNAL_FUNCTION, closure));
        assert!(!stable_closure(ZEND_USER_FUNCTION, 0));
        for excluded in [
            ZEND_ACC_FAKE_CLOSURE,
            ZEND_ACC_CALL_VIA_TRAMPOLINE,
            ZEND_ACC_GENERATOR,
            ZEND_ACC_DEPRECATED,
        ] {
            assert!(!stable_closure(ZEND_USER_FUNCTION, closure | excluded));
        }
    }
}
