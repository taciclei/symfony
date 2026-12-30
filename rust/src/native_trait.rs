//! Register the traits whose methods are written in Rust.
//! The bridge does the same with C macros for the traits declared there.

use ext_php_rs::ffi::{
    ZEND_ACC_PUBLIC, ZEND_ACC_TRAIT, ext_php_rs_compiler_globals, zend_class_entry,
    zend_execute_data, zend_function_entry, zend_internal_arg_info,
    zend_register_internal_class_ex,
};
use ext_php_rs::types::{ZendHashTable, ZendStr, Zval};
use std::ffi::CStr;
use std::ptr;

type Handler = unsafe extern "C" fn(*mut zend_execute_data, *mut Zval);

/// A public method without parameters.
pub(crate) struct Method {
    pub(crate) name: &'static CStr,
    /// The type of the result, as a mask of zend_type_info.h.
    pub(crate) returns: u32,
    pub(crate) handler: Handler,
    pub(crate) comment: Option<&'static CStr>,
}

/// The classes that extensions registered before the first request.
pub(crate) fn startup_classes<'a>() -> Option<&'a ZendHashTable> {
    // SAFETY: MINIT runs on the globals of the thread that starts PHP. No
    // reference survives the registration of another class.
    unsafe { ext_php_rs_compiler_globals().as_ref()?.class_table.as_ref() }
}

/// Add a trait to the classes of PHP. Only MINIT may call this, for a module
/// that stays loaded.
pub(crate) fn register<const N: usize>(name: &str, methods: [Method; N]) {
    let mut entries: Vec<_> = methods
        .into_iter()
        .map(|method| {
            // Zend keeps the address of the signature as long as the module,
            // and the class keeps the address of the entries.
            // Its first name is the number of required parameters.
            let info = Box::leak(Box::new(zend_internal_arg_info {
                name: ptr::null(),
                type_: ext_php_rs::ffi::zend_type {
                    ptr: ptr::null_mut(),
                    type_mask: method.returns,
                },
                default_value: ptr::null(),
            }));
            zend_function_entry {
                fname: method.name.as_ptr(),
                handler: Some(method.handler),
                arg_info: info,
                num_args: 0,
                flags: ZEND_ACC_PUBLIC,
                frameless_function_infos: ptr::null(),
                doc_comment: method.comment.map_or(ptr::null(), CStr::as_ptr),
            }
        })
        .collect();
    // SAFETY: Zend reads the entries up to the one without a name, and copies
    // them with the class. The bytes of an empty class entry are all zero.
    unsafe {
        entries.push(std::mem::zeroed());
        let mut entry: zend_class_entry = std::mem::zeroed();
        entry.name = ZendStr::new_interned(name, true).into_raw();
        entry.ce_flags = ZEND_ACC_TRAIT;
        entry.info.internal.builtin_functions = entries.leak().as_ptr();
        zend_register_internal_class_ex(&mut entry, ptr::null_mut());
    }
}
