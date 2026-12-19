mod accept_header;
mod accept_item;
mod cookie;
mod file;
mod file_bag;
mod filter;
mod header_utils;
mod headers;
mod input_bag;
mod internal;
mod ip;
mod matcher;
mod parameter_bag;
mod rate_limiter;
mod request;
mod request_stack;
mod response;
mod server_bag;
mod session;
mod uri_signer;
mod url_guard;
mod url_helper;

use std::cell::Cell;

use ext_php_rs::ffi::Bucket;
use ext_php_rs::prelude::ModuleBuilder;
use ext_php_rs::types::{ZendHashTable, Zval};

// Each unqualified call binds independently the first time PHP reaches it.
// Keep only the decisions, never a request's function or object pointers.
#[derive(Clone, Copy)]
enum BuiltinSite {
    Payload,
    Array,
    PayloadType,
    ArrayType,
    InputFilter,
    ParameterFilter,
    InputElement,
    ParameterElement,
    Locale,
}

thread_local! {
    static RESOLVED: Cell<u16> = const { Cell::new(0) };
}

impl BuiltinSite {
    fn bound(self) -> bool {
        RESOLVED.get() & (1 << (self as u8)) != 0
    }

    fn remember(self) {
        RESOLVED.set(RESOLVED.get() | (1 << (self as u8)));
    }

    fn standard(self, bind: bool) -> bool {
        if self.bound() {
            return true;
        }
        let standard = match self {
            Self::Payload | Self::Array => crate::values::builtin_function(
                r"symfony\component\httpfoundation\json_decode",
                "json_decode",
            ),
            Self::PayloadType | Self::ArrayType => crate::values::builtin_function(
                r"symfony\component\httpfoundation\get_debug_type",
                "get_debug_type",
            ),
            Self::Locale => crate::values::builtin_function(
                r"symfony\component\httpfoundation\class_exists",
                "class_exists",
            ),
            _ => crate::values::builtin_function(
                r"symfony\component\httpfoundation\filter_var",
                "filter_var",
            ),
        };
        if standard && bind {
            self.remember();
        }
        standard
    }
}

unsafe extern "C" {
    fn symfony_zend_packed_values(array: *const ZendHashTable) -> *const Zval;
    fn symfony_zend_dense_buckets(array: *const ZendHashTable) -> *const Bucket;
    fn symfony_zend_reset_read_slots(module_type: i32, module_number: i32) -> i32;
    fn symfony_zend_http_shutdown(module_type: i32, module_number: i32) -> i32;
    fn symfony_zend_http_startup(module_type: i32, module_number: i32) -> i32;
}

#[inline]
fn packed(array: &ZendHashTable) -> Option<&[Zval]> {
    if array.nNumUsed == 0 {
        return Some(&[]);
    }
    // SAFETY: The bridge rejects holes and mixed layouts. The borrowed
    // argument roots all elements. No callbacks run during traversal.
    let values = unsafe { symfony_zend_packed_values(array) };
    if values.is_null() {
        return None;
    }
    // SAFETY: The nonempty table has nNumUsed contiguous, initialized zvals.
    Some(unsafe { std::slice::from_raw_parts(values, array.nNumUsed as usize) })
}

// No callbacks or mutations of the input are allowed during a borrowed scan.
fn dense_buckets(array: &ZendHashTable) -> Option<&[Bucket]> {
    if array.nNumUsed == 0 {
        return Some(&[]);
    }
    // SAFETY: The bridge rejects packed arrays and holes. The array roots
    // all keys and values for the lifetime of the returned slice.
    let start = unsafe { symfony_zend_dense_buckets(array) };
    if start.is_null() {
        return None;
    }
    // SAFETY: The mixed table has nNumUsed contiguous, initialized buckets.
    Some(unsafe { std::slice::from_raw_parts(start, array.nNumUsed as usize) })
}

unsafe extern "C" fn reset_resolution(kind: i32, number: i32) -> i32 {
    // SAFETY: Reset request-local class metadata before any PHP code runs.
    unsafe { symfony_zend_reset_read_slots(kind, number) };
    RESOLVED.set(0);
    request_stack::reset_stack_resolution();
    url_guard::reset();
    headers::initial::reset();
    request::prepare::reset();
    0
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    let module = module
        .startup_function(symfony_zend_http_startup)
        .shutdown_function(symfony_zend_http_shutdown)
        .request_startup_function(reset_resolution)
        .request_shutdown_function(symfony_zend_reset_read_slots);
    let module = url_helper::register(uri_signer::register(module));
    let module = matcher::register(rate_limiter::register(session::register(module)));
    let module = request_stack::register(ip::register(file::register(accept_header::register(
        module,
    ))));
    let module = accept_item::register(header_utils::register(cookie::register(module)));
    response::register(request::register(file_bag::register(server_bag::register(
        headers::register(input_bag::register(filter::register(
            parameter_bag::register(module),
        ))),
    ))))
}
