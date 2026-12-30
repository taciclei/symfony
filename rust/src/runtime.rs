//! Bind the native build to Zend's persistent opcode cache at module startup.

use ext_php_rs::ffi::MODULE_PERSISTENT;
use ext_php_rs::prelude::*;
use std::ffi::{c_char, c_void};

unsafe extern "C" {
    fn zend_add_system_entropy(
        module_name: *const c_char,
        hook_name: *const c_char,
        data: *const c_void,
        size: usize,
    ) -> i32;
    fn symfony_zend_http_startup(module_type: i32, module_number: i32) -> i32;
}

unsafe extern "C" fn startup(kind: i32, number: i32) -> i32 {
    // PHP finalizes the system ID before dl() can run. Only permanent
    // modules may contribute to the persistent opcode cache.
    if kind as u32 == MODULE_PERSISTENT {
        let id = include_bytes!(concat!(env!("OUT_DIR"), "/build-id"));
        // SAFETY: Both names are NUL terminated. Zend consumes exactly
        // id.len() bytes from the static build identifier during MINIT.
        let result = unsafe {
            zend_add_system_entropy(
                c"symfony_rust".as_ptr(),
                c"build".as_ptr(),
                id.as_ptr().cast(),
                id.len(),
            )
        };
        if result != 0 {
            return result;
        }
        for register in [
            crate::dependency_injection::lookup::register,
            crate::dependency_injection::reset_call::register,
            crate::dependency_injection::reset_services::register,
            crate::http_kernel::router_listener::register,
            crate::uid::create::register,
            crate::serializer::register_direct,
            crate::property_access::register_direct,
            crate::routing::generator::register_direct,
            crate::routing::recognition::register_direct,
        ] {
            let result = register();
            if result != 0 {
                return result;
            }
        }
    }
    // SAFETY: Forward the unmodified module arguments from Zend's MINIT.
    unsafe { symfony_zend_http_startup(kind, number) }
}

pub(crate) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .constant(("SYMFONY_RUST_ABI_1", true, Default::default()))
        .startup_function(startup)
}
