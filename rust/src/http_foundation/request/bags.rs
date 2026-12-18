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
    offset: u32,
}

unsafe extern "C" {
    fn symfony_zend_bag_plan(receiver: &Zval, links: *mut Binding, count: usize) -> i32;
    fn symfony_zend_bag_remember(receiver: &Zval, links: *const Binding, count: usize);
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
    let inputs = [body, query, attributes, cookies, files, server];
    if !inputs.iter().all(|value| value.is_array()) {
        return Ok(false);
    }
    let mut bindings = [Binding::default(); super::BAGS.len()];
    // SAFETY: The bridge verifies this receiver and all six uninitialized
    // properties. It can copy at most bindings.len() entries into this array.
    match unsafe { symfony_zend_bag_plan(receiver, bindings.as_mut_ptr(), bindings.len()) } {
        1 => {}
        0 => {
            for (name, link) in super::BAGS.iter().zip(&mut bindings) {
                // SAFETY: Names are static literals. No PHP callback runs
                // while resolving these loaded classes and set hooks.
                if !unsafe { symfony_zend_bag_bind(receiver, name.as_ptr(), name.len(), link) } {
                    return Ok(false);
                }
            }
            // SAFETY: The complete layout belongs to this exact class.
            // Zend copies the metadata and clears it on request shutdown.
            unsafe { symfony_zend_bag_remember(receiver, bindings.as_ptr(), bindings.len()) };
        }
        _ => return Ok(false),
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
