mod binary;
mod cache;
mod conditional;
mod direct;
mod directives;
mod freshness;
mod json;
mod policy;
mod prepare;
mod redirect;
mod streamed;
mod transport;

pub(super) use streamed::reset_json_bindings;

use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::headers::cb;
use super::internal::call_closure;
use crate::registry::pending_exception;
use crate::values::CheckedCall;

// Resolve the live entry on each call. User code may change a referenced callback.
fn call_no_args(calls: &ZendHashTable, name: &str) -> PhpResult<Zval> {
    if let Some(callback) = calls.get(name)
        && let Some(value) = call_closure(callback, [])?
    {
        return Ok(value);
    }
    cb(calls, name, vec![])
}

fn bytes(value: &Zval) -> PhpResult<&[u8]> {
    value
        .dereference()
        .zend_str()
        .map(|value| value.as_bytes())
        .ok_or_else(|| PhpException::from("Expected a response string."))
}

fn status(value: &Zval) -> PhpResult<i64> {
    value
        .dereference()
        .long()
        .ok_or_else(|| PhpException::from("Expected a response status."))
}

#[php_function]
pub fn symfony_rust_http_response_initialize(
    response: &Zval,
    content: &Zval,
    status: i64,
) -> PhpResult {
    response.call_method("setContent", vec![content])?;
    pending_exception()?;
    response.call_method("setStatusCode", vec![&status])?;
    pending_exception()?;
    response.call_method("setProtocolVersion", vec![&"1.0"])?;
    pending_exception()
}

#[php_function]
pub fn symfony_rust_http_response_status(response: &Zval, calls: &ZendHashTable) -> PhpResult {
    cb(calls, "write", vec![])?;
    pending_exception()?;
    if response.call_method("isInvalid", vec![])?.coerce_to_bool() {
        cb(calls, "invalid", vec![])?;
    } else {
        cb(calls, "text", vec![])?;
    }
    pending_exception()
}

#[php_function]
pub fn symfony_rust_http_response_matches(kind: &str, read: &Zval) -> PhpResult<bool> {
    // A hook can throw on either read. Keep the closure rooted until Zend
    // returns and propagate a pending exception before inspecting its result.
    let read_status = || {
        let value = match call_closure(read, [])? {
            Some(value) => value,
            None => read.try_call(vec![])?,
        };
        status(&value)
    };
    direct::matches(kind.as_bytes(), read_status()?, read_status)?
        .ok_or_else(|| PhpException::from("Unknown response status predicate."))
}

#[php_function]
pub fn symfony_rust_http_response_redirect(any: bool, calls: &ZendHashTable) -> PhpResult<bool> {
    let code = status(&cb(calls, "status", vec![])?)?;
    Ok(direct::redirect(code) && (any || cb(calls, "location", vec![])?.coerce_to_bool()))
}

#[php_function]
pub fn symfony_rust_http_response_render(
    response: &Zval,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    let mut result = bytes(&cb(calls, "line", vec![])?)?.to_vec();
    result.extend_from_slice(b"\r\n");
    result.extend_from_slice(bytes(&cb(calls, "headers", vec![])?)?);
    result.extend_from_slice(b"\r\n");
    let content = response.call_method("getContent", vec![])?;
    if !content.dereference().is_false() {
        result.extend_from_slice(bytes(&content)?);
    }
    let mut value = Zval::null();
    value.set_binary(result);
    Ok(value)
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    let module = binary::register(streamed::register(json::register(redirect::register(
        module,
    ))));
    transport::register(freshness::register(conditional::register(cache::register(
        prepare::register(module),
    ))))
    .function(wrap_function!(symfony_rust_http_response_initialize))
    .function(wrap_function!(symfony_rust_http_response_status))
    .function(wrap_function!(symfony_rust_http_response_matches))
    .function(wrap_function!(symfony_rust_http_response_redirect))
    .function(wrap_function!(symfony_rust_http_response_render))
}
