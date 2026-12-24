//! A service factory receives the container, identifier and behavior.
use super::super::callback::{self, Callback};
use ext_php_rs::ffi::zend_function;
#[cfg(test)]
use ext_php_rs::ffi::{
    ZEND_ACC_CALL_VIA_TRAMPOLINE, ZEND_ACC_CLOSURE, ZEND_ACC_DEPRECATED, ZEND_ACC_GENERATOR,
    ZEND_USER_FUNCTION,
};
use ext_php_rs::types::Zval;
use std::mem::ManuallyDrop;

pub(super) struct Call {
    target: *const Zval,
    callback: Callback,
}

fn compatible(kind: u32, flags: u32, quick: u32) -> bool {
    callback::compatible(kind, flags, quick, 3)
}

impl Call {
    #[inline(always)]
    pub(super) fn bind(target: &Zval, factory: &Zval) -> Option<Self> {
        Some(Self {
            target,
            callback: Callback::bind(factory, compatible)?,
        })
    }

    pub(super) unsafe fn handler(&self) -> &zend_function {
        // SAFETY: The caller still roots the selected closure.
        unsafe { self.callback.handler() }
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
            self.callback.invoke(result, 3, args.as_mut_ptr());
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
