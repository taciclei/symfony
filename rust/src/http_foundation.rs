mod accept_header;
mod accept_item;
mod cookie;
mod file;
mod file_bag;
mod filter;
mod header_utils;
mod headers;
mod inherited;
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

use crate::values::{dense_buckets, packed};
use std::cell::Cell;

use ext_php_rs::prelude::ModuleBuilder;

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
    FileKeys,
    ParameterArrayType,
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
            Self::PayloadType | Self::ArrayType | Self::ParameterArrayType => {
                crate::values::builtin_function(
                    r"symfony\component\httpfoundation\get_debug_type",
                    "get_debug_type",
                )
            }
            Self::FileKeys => {
                crate::values::builtin_function(
                    r"symfony\component\httpfoundation\array_keys",
                    "array_keys",
                ) && crate::values::builtin_function(
                    r"symfony\component\httpfoundation\sort",
                    "sort",
                )
            }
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
    fn symfony_zend_reset_read_slots(module_type: i32, module_number: i32) -> i32;
    fn symfony_zend_http_shutdown(module_type: i32, module_number: i32) -> i32;
}

unsafe extern "C" fn reset_resolution(_kind: i32, _number: i32) -> i32 {
    RESOLVED.set(0);
    request_stack::reset_stack_resolution();
    headers::initial::reset();
    inherited::reset();
    request::prepare::reset();
    // SAFETY: Zend runs this hook on the current request's executor.
    unsafe { crate::dependency_injection::lookup::reset() };
    request::reset_bag_layouts();
    parameter_bag::reset();
    response::reset_json_bindings();
    session::layout::reset();
    crate::http_kernel::router_listener::reset();
    crate::uid::create::reset();
    0
}

// Session handlers and output callbacks can still fill the matcher and route
// caches after RSHUTDOWN. Release them once the last PHP callback has run.
// The next request must never free data belonging to this request's heap.
unsafe extern "C" fn finish_request() -> i32 {
    // SAFETY: Zend runs this hook on the current request's executor.
    unsafe { crate::dependency_injection::lookup::reset() };
    inherited::reset();
    request::reset_bag_layouts();
    parameter_bag::reset();
    response::reset_json_bindings();
    session::layout::reset();
    crate::http_kernel::router_listener::reset();
    crate::uid::create::reset();
    request_stack::reset::forget();
    // SAFETY: PHP invokes this hook before freeing request memory. The
    // reset routine ignores both arguments and calls no userland code.
    unsafe { symfony_zend_reset_read_slots(0, 0) }
}

/// Register the functions that need no parameter parsing.
pub(crate) fn register_direct(kind: u32) -> i32 {
    [
        request::register_direct,
        headers::register_direct,
        input_bag::register_direct,
    ]
    .into_iter()
    .map(|register| register(kind))
    .find(|result| *result != 0)
    .unwrap_or(0)
}

/// Add the traits of this component that the bridge does not declare.
pub(crate) fn register_traits() {
    request_stack::reset::register();
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    let module = crate::runtime::register(module)
        .shutdown_function(symfony_zend_http_shutdown)
        .request_startup_function(reset_resolution)
        .post_deactivate_function(finish_request);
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
