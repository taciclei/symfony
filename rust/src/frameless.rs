//! Register functions that opcache calls without a frame.
//! The bridge does the same with C macros for the functions declared there.

use ext_php_rs::ffi::{
    _ZEND_SEND_MODE_SHIFT, MAY_BE_ANY, MODULE_PERSISTENT, zend_class_entry, zend_execute_data,
    zend_frameless_function_info, zend_function_entry, zend_internal_arg_info, zend_type,
    zend_wrong_parameters_count_error,
};
use ext_php_rs::types::{ZendHashTable, Zval};
use std::ffi::CStr;
use std::ptr;

unsafe extern "C" {
    fn zend_register_functions(
        scope: *mut zend_class_entry,
        entries: *const zend_function_entry,
        table: *mut ZendHashTable,
        kind: i32,
    ) -> i32;
}

type Regular = unsafe extern "C" fn(*mut zend_execute_data, *mut Zval);

/// A function of N parameters. INFO is N + 1: the result comes first.
pub(crate) struct Function<const INFO: usize> {
    name: &'static CStr,
    regular: Regular,
    info: [zend_internal_arg_info; INFO],
    direct: [zend_frameless_function_info; 2],
}

// SAFETY: The descriptors only hold null pointers, static names and the
// addresses of functions. No PHP value is stored here.
unsafe impl<const INFO: usize> Sync for Function<INFO> {}

const fn argument(name: *const std::ffi::c_char, mask: u32) -> zend_internal_arg_info {
    zend_internal_arg_info {
        name,
        type_: zend_type {
            ptr: ptr::null_mut(),
            type_mask: mask,
        },
        default_value: ptr::null(),
    }
}

impl<const INFO: usize> Function<INFO> {
    pub(crate) const fn new(
        name: &'static CStr,
        returns: u32,
        parameters: [&'static CStr; INFO],
        regular: Regular,
        direct: *mut std::ffi::c_void,
    ) -> Self {
        // Zend reads the number of required parameters in the first name.
        let mut info = [const { argument(ptr::without_provenance(INFO - 1), MAY_BE_ANY) }; INFO];
        info[0].type_.type_mask = returns;
        let mut i = 1;
        while i < INFO {
            info[i].name = parameters[i].as_ptr();
            i += 1;
        }
        Self {
            name,
            regular,
            info,
            direct: [
                zend_frameless_function_info {
                    handler: direct,
                    num_args: INFO as u32 - 1,
                },
                zend_frameless_function_info {
                    handler: ptr::null_mut(),
                    num_args: 0,
                },
            ],
        }
    }

    /// Receive the parameter at this position by reference, from 1.
    pub(crate) const fn by_reference(mut self, position: usize) -> Self {
        self.info[position].type_.type_mask |= 1 << _ZEND_SEND_MODE_SHIFT;
        self
    }

    /// Declare another type than mixed for the parameter at this position.
    /// PHP does not check it: the function does.
    pub(crate) const fn typed(mut self, position: usize, mask: u32) -> Self {
        self.info[position].type_.type_mask = mask;
        self
    }

    /// A function that PHP always calls with a frame, because it can run PHP
    /// code or throw.
    pub(crate) const fn framed(
        name: &'static CStr,
        returns: u32,
        parameters: [&'static CStr; INFO],
        regular: Regular,
    ) -> Self {
        let mut function = Self::new(name, returns, parameters, regular, ptr::null_mut());
        function.direct[0].num_args = 0;
        function
    }

    pub(crate) fn register(&'static self) -> i32 {
        self.register_for(MODULE_PERSISTENT)
    }

    /// Register for a module that dl() may load. PHP must not keep its direct
    /// handlers in cached code.
    pub(crate) fn register_for(&'static self, kind: u32) -> i32 {
        let entries = [
            zend_function_entry {
                fname: self.name.as_ptr(),
                handler: Some(self.regular),
                arg_info: self.info.as_ptr(),
                num_args: INFO as u32 - 1,
                flags: 0,
                frameless_function_infos: if kind == MODULE_PERSISTENT {
                    self.direct.as_ptr()
                } else {
                    ptr::null()
                },
                doc_comment: ptr::null(),
            },
            zend_function_entry {
                fname: ptr::null(),
                handler: None,
                arg_info: ptr::null(),
                num_args: 0,
                flags: 0,
                frameless_function_infos: ptr::null(),
                doc_comment: ptr::null(),
            },
        ];
        // SAFETY: Zend copies the entries up to the terminator. The names,
        // the signature and the handlers are static.
        unsafe {
            zend_register_functions(
                ptr::null_mut(),
                entries.as_ptr(),
                ptr::null_mut(),
                kind as i32,
            )
        }
    }
}

const SLOTS: usize = size_of::<zend_execute_data>().div_ceil(size_of::<Zval>());

/// The variable of the caller behind a parameter received by reference.
///
/// # Safety
///
/// Zend must be calling an internal function with this frame, which declares
/// this parameter by reference and received it. The position starts from 1.
pub(crate) unsafe fn variable(call: *mut zend_execute_data, position: usize) -> *mut Zval {
    // SAFETY: Zend stores the reference in the frame. It lives as long as it.
    unsafe {
        let slot = call.cast::<Zval>().add(SLOTS + position - 1);
        &raw mut (*(*slot).value.ref_).val
    }
}

/// Borrow the arguments of an ordinary call, or report a wrong count.
///
/// # Safety
///
/// Zend must be calling an internal function with this frame.
pub(crate) unsafe fn arguments<'a, const N: usize>(
    call: *mut zend_execute_data,
) -> Option<[&'a Zval; N]> {
    // SAFETY: The arguments follow the frame. It owns them during the call.
    unsafe {
        if (*call).This.u2.num_args as usize != N {
            zend_wrong_parameters_count_error(N as u32, N as u32);
            return None;
        }
        let first = call.cast::<Zval>().add(SLOTS);
        Some(std::array::from_fn(|i| (*first.add(i)).dereference()))
    }
}

/// Declare both entries of a function whose result comes from $read.
macro_rules! frameless {
    ($function:ident, $name:literal, $returns:expr, $read:path, $($argument:ident: $parameter:literal),+) => {
        static $function: crate::frameless::Function<{ [$($parameter),+].len() + 1 }> = {
            unsafe extern "C" fn direct(result: *mut Zval, $($argument: *mut Zval),+) {
                // SAFETY: Zend supplies live arguments and an empty result.
                unsafe { result.write($read($((*$argument).dereference()),+)) };
            }
            unsafe extern "C" fn regular(
                call: *mut ext_php_rs::ffi::zend_execute_data,
                result: *mut Zval,
            ) {
                // SAFETY: Zend supplies the frame and an empty result.
                unsafe {
                    if let Some([$($argument),+]) = crate::frameless::arguments(call) {
                        result.write($read($($argument),+));
                    }
                }
            }
            crate::frameless::Function::new(
                $name,
                $returns,
                [c"", $($parameter),+],
                regular,
                direct as *mut std::ffi::c_void,
            )
        };
    };
}
pub(crate) use frameless;

/// Declare a function that can run PHP code. $read returns a PhpResult.
macro_rules! framed {
    ($function:ident, $name:literal, $returns:expr, $read:path, $($argument:ident: $parameter:literal),+
        $(; $position:literal: $mask:expr)?) => {
        static $function: crate::frameless::Function<{ [$($parameter),+].len() + 1 }> = {
            unsafe extern "C" fn regular(
                call: *mut ext_php_rs::ffi::zend_execute_data,
                result: *mut Zval,
            ) {
                // SAFETY: Zend supplies the frame and an empty result.
                unsafe {
                    let Some([$($argument),+]) = crate::frameless::arguments(call) else {
                        return;
                    };
                    match $read($($argument),+) {
                        Ok(value) => result.write(value),
                        Err(error) => {
                            if !ext_php_rs::zend::ExecutorGlobals::has_exception() {
                                let _ = error.throw();
                            }
                        }
                    }
                }
            }
            crate::frameless::Function::framed(
                $name,
                $returns,
                [c"", $($parameter),+],
                regular,
            )
            $(.typed($position, $mask))?
        };
    };
}
pub(crate) use framed;
