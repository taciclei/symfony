//! Preserve the public PHP frame when a service needs argument conversion
//! or a private reader. Never keep map or property borrows across user code.
use std::ffi::{CStr, c_char};
use std::ptr;

use ext_php_rs::ffi::{
    IS_LONG, IS_PTR, IS_STRING, ZEND_ACC_PRIVATE, ZEND_ACC_STATIC, zend_call_known_function,
    zend_execute_data, zend_function, zend_hash_str_find, zend_object, zend_throw_error,
};
use ext_php_rs::types::Zval;

use super::{CONTAINER, Operation};
use crate::registry::symfony_zend_has_exception;

const FIRST: usize = size_of::<zend_execute_data>().div_ceil(size_of::<Zval>());

unsafe extern "C" {
    fn zend_missing_arg_error(call: *const zend_execute_data);
    fn zend_verify_return_error(func: *const zend_function, value: *const Zval);
    fn zend_call_known_instance_method_with_2_params(
        reader: *mut zend_function,
        owner: *mut zend_object,
        result: *mut Zval,
        id: *mut Zval,
        behavior: *mut Zval,
    );
    fn symfony_zend_coerce_scalar(
        call: *mut zend_execute_data,
        value: *mut Zval,
        mask: u32,
        expected: *const c_char,
        argument: u32,
    ) -> bool;
}

fn detach(slot: &mut Zval) {
    if slot.is_reference() {
        // Copy the live value before releasing this frame's reference.
        // Coercion must leave the caller's variable untouched.
        *slot = slot.dereference().shallow_clone();
    }
}

// The fast paths already checked ordinary strings and integers. Coercion
// can call __toString(), throw, or replace a service before selection.
#[cold]
pub(super) unsafe fn arguments(call: *mut zend_execute_data, operation: Operation) -> bool {
    // SAFETY: Zend owns the call frame. Check each argument count before
    // accessing a slot and end each borrow before a possible callback.
    unsafe {
        let count = (*call).This.u2.num_args;
        if count == 0 {
            zend_missing_arg_error(call);
            return false;
        }
        let id = call.cast::<Zval>().add(FIRST);
        detach(&mut *id);
        if !(*id).is_string()
            && !symfony_zend_coerce_scalar(call, id, 1 << IS_STRING, c"string".as_ptr(), 1)
        {
            return false;
        }
        if operation == Operation::Get && count >= 2 {
            let behavior = id.add(1);
            detach(&mut *behavior);
            if !(*behavior).is_long()
                && !symfony_zend_coerce_scalar(call, behavior, 1 << IS_LONG, c"int".as_ptr(), 2)
            {
                return false;
            }
        }
    }
    true
}

#[inline]
pub(super) unsafe fn check_result(call: *mut zend_execute_data, result: *mut Zval) {
    // SAFETY: The call owns a completed return slot. Preserve any exception
    // raised by the factory, including when Zend left an undefined result.
    unsafe {
        detach(&mut *result);
        if !(*result).is_object() && !(*result).is_null() && !symfony_zend_has_exception() {
            zend_verify_return_error((*call).func, result);
        }
    }
}

pub(super) fn private_reader(flags: u32) -> bool {
    flags & (ZEND_ACC_PRIVATE | ZEND_ACC_STATIC) == ZEND_ACC_PRIVATE
}

#[cold]
pub(super) unsafe fn find_reader(
    frame: &zend_execute_data,
    declaring: &str,
    key: &CStr,
) -> Option<*mut zend_function> {
    // SAFETY: Only the current frame's declaring class can supply the
    // private fallback. A subclass can have a different private reader.
    unsafe {
        let scope = frame.func.as_ref()?.common.scope.as_ref()?;
        if scope.name()? != declaring || !frame.This.object()?.instance_of(scope) {
            return None;
        }
        let slot =
            zend_hash_str_find(&scope.function_table, key.as_ptr(), key.count_bytes()).as_ref()?;
        if u32::from(slot.u1.v.type_) != IS_PTR {
            return None;
        }
        let reader = slot.value.ptr.cast::<zend_function>();
        let method = &reader.as_ref()?.common;
        (ptr::eq(method.scope, scope) && private_reader(method.fn_flags)).then_some(reader)
    }
}

fn name(operation: Operation) -> &'static CStr {
    match operation {
        Operation::Get => c"getservicescoped",
        Operation::Has => c"hasservicescoped",
        Operation::Initialized => c"initializedservicescoped",
    }
}

#[cold]
unsafe fn reader(call: *mut zend_execute_data, operation: Operation) -> Option<*mut zend_function> {
    // SAFETY: The active method supplies the declaring scope and receiver.
    unsafe {
        let reader = find_reader(&*call, CONTAINER, name(operation));
        if reader.is_none() {
            zend_throw_error(
                ptr::null_mut(),
                c"ContainerAvailability requires a Symfony container.".as_ptr(),
            );
        }
        reader
    }
}

#[cold]
pub(super) unsafe fn availability(
    call: *mut zend_execute_data,
    result: *mut Zval,
    operation: Operation,
) {
    // SAFETY: Argument conversion checks slot one. Zend roots the receiver
    // and copies that argument before any lazy initialization can run.
    unsafe {
        if arguments(call, operation)
            && let Some(method) = reader(call, operation)
        {
            let owner = (*call).This.value.obj;
            zend_call_known_function(
                method,
                owner,
                (*owner).ce,
                result,
                1,
                call.cast::<Zval>().add(FIRST),
                ptr::null_mut(),
            );
        }
    }
}

#[cold]
pub(super) unsafe fn service(call: *mut zend_execute_data, result: *mut Zval, mode: i64) {
    // SAFETY: The public handler already validated the identifier and mode.
    // The default mode need not occupy a slot on an internal call.
    unsafe {
        if let Some(method) = reader(call, Operation::Get) {
            let mut behavior = Zval::new();
            behavior.set_long(mode);
            zend_call_known_instance_method_with_2_params(
                method,
                (*call).This.value.obj,
                result,
                call.cast::<Zval>().add(FIRST),
                &mut behavior,
            );
            check_result(call, result);
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn service_readers_use_the_declared_private_methods() {
        assert_eq!(name(Operation::Get), c"getservicescoped");
        assert_eq!(name(Operation::Has), c"hasservicescoped");
        assert_eq!(name(Operation::Initialized), c"initializedservicescoped");
    }
}
