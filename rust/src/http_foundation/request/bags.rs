use crate::registry::{copy, pending_exception};
use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::Zval;
use std::ffi::c_void;

#[repr(C)]
#[derive(Clone, Copy, Default)]
struct Binding {
    class: *mut c_void,
    setter: *mut c_void,
}

unsafe extern "C" {
    fn symfony_zend_bag_target(receiver: &Zval) -> bool;
    fn symfony_zend_bag_bind(
        receiver: &Zval,
        name: *const u8,
        length: usize,
        link: &mut Binding,
    ) -> bool;
    fn symfony_zend_bag_publish(receiver: &Zval, link: &Binding, parameters: &Zval);
}

// Resolve every constructor before the first publication. A cold autoloader,
// populated object or subclass must retain the scoped callbacks instead.
#[php_function]
#[php(sensitive(receiver, body, query, attributes, cookies, files, server))]
pub fn symfony_rust_request_bags(
    receiver: &Zval,
    body: &Zval,
    query: &Zval,
    attributes: &Zval,
    cookies: &Zval,
    files: &Zval,
    server: &Zval,
) -> PhpResult<bool> {
    // SAFETY: The input remains rooted while Zend checks the class and
    // excludes lazy instances and observers. No user code runs during binding.
    if !unsafe { symfony_zend_bag_target(receiver) } {
        return Ok(false);
    }
    let inputs = [body, query, attributes, cookies, files, server];
    let mut bindings = [Binding::default(); 6];
    for ((name, value), link) in super::BAGS.iter().zip(inputs).zip(&mut bindings) {
        if !value.is_array() {
            return Ok(false);
        }
        // SAFETY: Names are static literals. The output receives only class
        // metadata for the exact non-lazy receiver and its public bag types.
        if !unsafe { symfony_zend_bag_bind(receiver, name.as_ptr(), name.len(), link) } {
            return Ok(false);
        }
    }
    let receiver = copy(receiver);
    for (link, value) in bindings.iter().zip(inputs) {
        // SAFETY: The receiver and by-value arguments are rooted for this
        // call. Zend retains class metadata throughout the request and runs
        // the actual PHP constructor and set hook.
        unsafe { symfony_zend_bag_publish(&receiver, link, value) };
        pending_exception()?;
    }
    Ok(true)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_request_bags))
}
