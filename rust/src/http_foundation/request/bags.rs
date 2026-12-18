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
    fn symfony_zend_bag_publish(receiver: &Zval, link: &Binding, parameters: &Zval) -> bool;
}

// Resolve every constructor before the first publication. A cold autoloader,
// populated object or subclass must retain the scoped callbacks instead.
#[unsafe(no_mangle)]
extern "C" fn symfony_request_bags(args: &[Zval; 7]) -> bool {
    let [receiver, inputs @ ..] = args;
    if !inputs.iter().all(|value| value.is_array()) {
        return false;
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
                    return false;
                }
            }
            // SAFETY: The complete layout belongs to this exact class.
            // Zend copies the metadata and clears it on request shutdown.
            unsafe { symfony_zend_bag_remember(receiver, bindings.as_ptr(), bindings.len()) };
        }
        _ => return false,
    }
    for (link, value) in bindings.iter().zip(inputs) {
        // SAFETY: The PHP call frame owns all seven arguments until this
        // function returns. Zend retains class metadata for the request.
        if !unsafe { symfony_zend_bag_publish(receiver, link, value) } {
            // Leave the original exception pending. Never replay prior writes.
            return false;
        }
    }
    true
}
