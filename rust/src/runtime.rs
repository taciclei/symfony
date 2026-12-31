//! Bind the native build to Zend's persistent opcode cache at module startup.

use crate::native_trait::startup_classes;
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
    fn zend_register_bool_constant(
        name: *const c_char,
        length: usize,
        value: bool,
        flags: i32,
        module_number: i32,
    );
}

/// The flag of zend_constants.h for a constant that lives as long as PHP.
const CONST_PERSISTENT: i32 = 1;

/// The traits that replace a file of the PHP components, in lower case.
const TRAITS: [&str; 19] = [
    r"symfony\component\dependencyinjection\internal\containeravailability",
    r"symfony\component\eventdispatcher\internal\argumentreads",
    r"symfony\component\eventdispatcher\internal\dispatchmethods",
    r"symfony\component\eventdispatcher\internal\listenerpriority",
    r"symfony\component\eventdispatcher\internal\listenerreads",
    r"symfony\component\httpfoundation\internal\cachecontrolmethods",
    r"symfony\component\httpfoundation\internal\headerbagconstructor",
    r"symfony\component\httpfoundation\internal\inputbagmethods",
    r"symfony\component\httpfoundation\internal\parameterbagconstructor",
    r"symfony\component\httpfoundation\internal\parameterbagmethods",
    r"symfony\component\httpfoundation\internal\requestdatamethods",
    r"symfony\component\httpfoundation\internal\requestformatmethods",
    r"symfony\component\httpfoundation\internal\requestlocalemethods",
    r"symfony\component\httpfoundation\internal\requestreadmethods",
    r"symfony\component\httpfoundation\internal\requestsessionmethods",
    r"symfony\component\httpfoundation\internal\requeststackmethods",
    r"symfony\component\httpfoundation\internal\requeststackreset",
    r"symfony\component\httpfoundation\internal\responsecachemethods",
    r"symfony\component\httpfoundation\internal\responsestatus",
];

/// Tell PHP once that no file of these traits is needed. Each class would
/// otherwise look for its own traits in every request. A preloader, dl() and a
/// debug build keep the PHP traits, so they do not have this constant.
fn announce_traits(number: i32) -> i32 {
    let stack = r"symfony\component\httpfoundation\internal\requeststackmethods";
    // The bridge decides whether this process can use native traits.
    if startup_classes().is_some_and(|classes| classes.get(stack).is_some()) {
        crate::http_foundation::register_traits();
    }
    if !startup_classes()
        .is_some_and(|classes| TRAITS.iter().all(|name| classes.get(*name).is_some()))
    {
        return 0;
    }
    let name = c"SYMFONY_RUST_TRAITS_1";
    // SAFETY: Zend copies the name. OPcache replaces the constant in the files
    // that it keeps, so they must not serve a process that preloads classes.
    unsafe {
        zend_register_bool_constant(
            name.as_ptr(),
            name.count_bytes(),
            true,
            CONST_PERSISTENT,
            number,
        );
        zend_add_system_entropy(
            c"symfony_rust".as_ptr(),
            c"traits".as_ptr(),
            name.as_ptr().cast(),
            name.count_bytes(),
        )
    }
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
    let result = crate::http_foundation::register_direct(kind as u32);
    if result != 0 {
        return result;
    }
    // SAFETY: Forward the unmodified module arguments from Zend's MINIT.
    let result = unsafe { symfony_zend_http_startup(kind, number) };
    if result != 0 || kind as u32 != MODULE_PERSISTENT {
        return result;
    }
    announce_traits(number)
}

pub(crate) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .constant(("SYMFONY_RUST_ABI_1", true, Default::default()))
        .startup_function(startup)
}
