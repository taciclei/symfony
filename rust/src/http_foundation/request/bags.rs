use ext_php_rs::types::{ZendHashTable, Zval};
use std::ffi::c_void;

#[repr(C)]
#[derive(Clone, Copy, Default)]
struct Binding {
    class: *mut c_void,
    setter: *mut c_void,
    offset: u32,
}

unsafe extern "C" {
    fn symfony_zend_copy_plan(receiver: &Zval, links: *mut Binding, count: usize) -> bool;
    fn symfony_zend_bag_plan(receiver: &Zval, links: *mut Binding, count: usize) -> i32;
    fn symfony_zend_bag_remember(receiver: &Zval, links: *const Binding, count: usize);
    fn symfony_zend_bag_bind(
        receiver: &Zval,
        name: *const u8,
        length: usize,
        link: &mut Binding,
        cloning: bool,
    ) -> bool;
    fn symfony_zend_bag_publish(receiver: &Zval, link: &Binding, parameters: &Zval) -> bool;
}

// Resolve every constructor before the first publication. A cold autoloader,
// populated object or overridden hook must retain the scoped callbacks instead.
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
                if !unsafe {
                    symfony_zend_bag_bind(receiver, name.as_ptr(), name.len(), link, false)
                } {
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

// The clone has already received all seven bags. A null replacement
// preserves that clone, while an empty array requests a new empty bag.
#[unsafe(no_mangle)]
extern "C" fn symfony_request_replacements(args: &[Zval; 7]) -> bool {
    let [receiver, body, query, attributes, cookies, files, server] = args;
    let inputs = [query, body, attributes, cookies, files, server];
    if !inputs.iter().all(|v| v.is_null() || v.is_array()) {
        return false;
    }
    let mut links = [Binding::default(); super::COPY_BAGS.len()];
    // SAFETY: The bridge copies only the verified slots for this receiver,
    // in the same order as the clone. A callback can reenter duplication.
    if !unsafe { symfony_zend_copy_plan(receiver, links.as_mut_ptr(), links.len()) } {
        return false;
    }
    for (link, input) in links.iter().zip(inputs) {
        if input.is_null() {
            continue;
        }
        // SAFETY: The by-value PHP frame owns all seven arguments. Keep
        // exceptions pending and never replay an earlier publication.
        if !unsafe { symfony_zend_bag_publish(receiver, link, input) } {
            break;
        }
    }
    true
}

// An explicit null is an attribute, even though the cached request format
// can still fall back to the source. Read the target first, just like has().
#[unsafe(no_mangle)]
extern "C" fn symfony_request_inherit_format(
    source: &ZendHashTable,
    target: &ZendHashTable,
) -> bool {
    target.get("_format").is_none() && source.get("_format").is_some()
}

// Cloning starts with query before request and always copies headers.
// This list intentionally excludes the session and the request body stream.
#[unsafe(no_mangle)]
extern "C" fn symfony_request_clone_bind(receiver: &Zval, links: &mut [Binding; 7]) -> bool {
    super::COPY_BAGS
        .into_iter()
        .chain(["headers"])
        .zip(links)
        .all(|(name, link)| {
            // SAFETY: Names are static. Only loaded class metadata is read
            // while filling the caller's seven request-local bindings.
            unsafe { symfony_zend_bag_bind(receiver, name.as_ptr(), name.len(), link, true) }
        })
}
