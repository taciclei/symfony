//! Resolve only an ordinary user closure. Zend retains the closure and
//! copies arguments into its frame before executing PHP code.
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

#[inline(always)]
pub(super) fn closure(value: &Zval) -> Option<*mut zend_object> {
    if !value.is_object() {
        return None;
    }
    // SAFETY: The value roots the object. Zend initializes the Closure
    // class at startup and keeps it for the life of the engine.
    unsafe {
        let object = value.value.obj;
        ((*object).ce == zend_ce_closure).then_some(object)
    }
}

pub(super) struct Callback {
    function: *mut zend_function,
    receiver: *mut zend_object,
    scope: *mut zend_class_entry,
}

// Zend's QUICK_ARG_SHOULD_BE_SENT_BY_REF packs two bits per argument.
// The function kind occupies the first byte of the union.
pub(super) fn compatible(kind: u32, flags: u32, quick: u32, arity: usize) -> bool {
    const MASK: u32 =
        ZEND_ACC_CLOSURE | ZEND_ACC_CALL_VIA_TRAMPOLINE | ZEND_ACC_DEPRECATED | ZEND_ACC_GENERATOR;
    let arguments = if cfg!(target_endian = "little") {
        quick >> 8
    } else {
        quick
    };
    kind == ZEND_USER_FUNCTION
        && flags & MASK == ZEND_ACC_CLOSURE
        && (2..=4).contains(&arity)
        && arguments & ((1 << (arity * 2)) - 1) == 0
}

impl Callback {
    #[inline(always)]
    pub(super) fn bind(
        factory: &Zval,
        accepts: impl FnOnce(u32, u32, u32) -> bool,
    ) -> Option<Self> {
        let object = closure(factory)?;
        let mut call = Self {
            function: ptr::null_mut(),
            receiver: ptr::null_mut(),
            scope: ptr::null_mut(),
        };
        // SAFETY: The map or static slot roots this object. PHP initializes
        // zend_ce_closure at startup. Only its own handler may be resolved.
        unsafe {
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
            accepts(
                u32::from(function.type_),
                function.common.fn_flags,
                function.quick_arg_flags,
            )
            .then_some(call)
        }
    }

    // The factory and receiver must still be rooted by the selecting frame.
    pub(super) unsafe fn handler(&self) -> &zend_function {
        // SAFETY: bind validated the pointer and the caller has not yielded.
        unsafe { &*self.function }
    }

    pub(super) fn receiver(&self) -> *mut zend_object {
        self.receiver
    }

    // No VM calls may intervene between binding and invocation. The slots
    // are copies on our stack and must match the validated argument count.
    #[inline(always)]
    pub(super) unsafe fn invoke(self, result: *mut Zval, count: u32, args: *mut Zval) {
        // SAFETY: The caller roots the closure and all arguments. Zend
        // creates its own frame and owns the returned value or exception.
        unsafe {
            zend_call_known_function(
                self.function,
                self.receiver,
                self.scope,
                result,
                count,
                args,
                ptr::null_mut(),
            );
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn check_every_supplied_locator_argument_including_the_last_one() {
        let shift = if cfg!(target_endian = "little") { 8 } else { 0 };
        for arity in 2..=4 {
            for bit in 0..12 {
                assert_eq!(
                    compatible(
                        ZEND_USER_FUNCTION,
                        ZEND_ACC_CLOSURE,
                        1 << (shift + bit),
                        arity
                    ),
                    bit >= arity * 2,
                );
            }
        }
        for arity in [0, 1, 5, usize::MAX] {
            assert!(!compatible(ZEND_USER_FUNCTION, ZEND_ACC_CLOSURE, 0, arity));
        }
    }
}
