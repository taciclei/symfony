//! Describe plain PHP closures without executing them. Other callables need
//! the trait's ReflectionFunction behavior, including partially cached types.
use std::ffi::c_char;

use ext_php_rs::boxed::ZBox;
use ext_php_rs::ffi::{
    _ZEND_TYPE_ITERABLE_BIT, _ZEND_TYPE_NULLABLE_BIT, GC_IMMUTABLE, IS_INTERNED_STRING_EX,
    IS_STRING_EX, ZEND_ACC_CALL_VIA_TRAMPOLINE, ZEND_ACC_HAS_RETURN_TYPE, ZEND_USER_FUNCTION,
    zend_execute_data, zend_function, zend_object, zend_string, zend_type,
};
use ext_php_rs::types::{ZendStr, Zval};

use super::{bindings, closure, factory, inspect, table};
use crate::dependency_injection::locator_map::{self, unknown};

unsafe extern "C" {
    fn zend_get_closure_method_def(object: *mut zend_object) -> *const zend_function;
    fn zend_type_to_string(hint: zend_type) -> *mut zend_string;
    fn zend_string_concat2(
        left: *const c_char,
        left_len: usize,
        right: *const c_char,
        right_len: usize,
    ) -> *mut zend_string;
}

fn prefix(hint: u32, name: &[u8]) -> bool {
    factory::prefix_nullable(name, hint & _ZEND_TYPE_NULLABLE_BIT != 0)
}

#[inline(always)]
fn describe(value: &Zval) -> Option<Zval> {
    let object = closure(value.dereference())?;
    // SAFETY: A live Closure owns the method. Only a user function with
    // return metadata has the extra arg_info slot before the parameters.
    let hint = unsafe {
        let function = &zend_get_closure_method_def(object).as_ref()?.common;
        if u32::from(function.type_) != ZEND_USER_FUNCTION
            || function.fn_flags & ZEND_ACC_CALL_VIA_TRAMPOLINE != 0
        {
            return None;
        }
        if function.fn_flags & ZEND_ACC_HAS_RETURN_TYPE == 0 || function.arg_info.is_null() {
            return Some(unknown());
        }
        (*function.arg_info.sub(1)).type_
    };
    let mut name = if hint.type_mask & _ZEND_TYPE_ITERABLE_BIT != 0 {
        ZendStr::new(b"iterable", false)
    } else {
        // SAFETY: The live method owns hint. Zend returns an owned
        // string that can also be an interned built-in name.
        unsafe { ZBox::from_raw(zend_type_to_string(hint)) }
    };
    if prefix(hint.type_mask, name.as_bytes()) {
        // SAFETY: Both byte ranges remain live until Zend has copied
        // their contents into the new owned string.
        name = unsafe {
            ZBox::from_raw(zend_string_concat2(
                c"?".as_ptr(),
                1,
                name.as_bytes().as_ptr().cast(),
                name.as_bytes().len(),
            ))
        };
    }
    let mut result = Zval::new();
    // SAFETY: The string is live and the destination is fresh. As in
    // ZVAL_STR, only a non-interned string transfers a counted reference.
    let interned = unsafe { name.gc.u.type_info } & GC_IMMUTABLE != 0;
    result.u1.type_info = if interned {
        IS_INTERNED_STRING_EX
    } else {
        IS_STRING_EX
    };
    result.value.str_ = name.into_raw();
    Some(result)
}

unsafe fn types(frame: &zend_execute_data) -> Option<Zval> {
    if !frame.This.is_object() || frame.func.is_null() {
        return None;
    }
    let object = frame.This.object()?;
    if object.is_lazy() {
        return None;
    }
    // SAFETY: The verified declaring class owns the private array. No
    // callback can run while the map is borrowed or before publication.
    let map = unsafe {
        let layout = match bindings().runtime {
            Some(layout) if layout.owner.as_ptr() == object.ce && layout.types == frame.func => {
                layout
            }
            _ => inspect(frame, object, true)?,
        };
        table(&frame.This, layout.factories)?
    };
    locator_map::types(map, describe)
}

#[unsafe(no_mangle)]
unsafe extern "C" fn symfony_factory_types(result: *mut Zval, frame: *mut zend_execute_data) {
    // SAFETY: Zend supplies a fresh return slot and an optional caller.
    unsafe {
        let value = frame.as_ref().and_then(|caller| types(caller));
        result.write(value.unwrap_or_else(Zval::new));
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn use_the_nullability_bit_independently_of_iterable_syntax() {
        let iterable = _ZEND_TYPE_ITERABLE_BIT;
        assert!(!prefix(iterable, b"iterable"));
        assert!(prefix(iterable | _ZEND_TYPE_NULLABLE_BIT, b"iterable"));
        assert!(!prefix(_ZEND_TYPE_NULLABLE_BIT, b"?object"));
        assert!(prefix(_ZEND_TYPE_NULLABLE_BIT, b"int|string|null"));
    }
}
