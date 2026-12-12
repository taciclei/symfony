mod binary;
mod cache;
mod conditional;
mod freshness;
mod json;
mod prepare;
mod redirect;
mod streamed;
mod transport;

use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::headers::cb;
use crate::registry::pending_exception;
use crate::values::CheckedCall;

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
    let code = status(&read.try_call(vec![])?)?;
    let upper = match kind {
        "isInvalid" => return Ok(code < 100 || status(&read.try_call(vec![])?)? >= 600),
        "isInformational" => 200,
        "isSuccessful" => 300,
        "isRedirection" => 400,
        "isClientError" => 500,
        "isServerError" => 600,
        "isOk" => return Ok(code == 200),
        "isForbidden" => return Ok(code == 403),
        "isNotFound" => return Ok(code == 404),
        "isEmpty" => return Ok(matches!(code, 204 | 304)),
        _ => return Err(PhpException::from("Unknown response status predicate.")),
    };
    Ok(code >= upper - 100 && status(&read.try_call(vec![])?)? < upper)
}

#[php_function]
pub fn symfony_rust_http_response_redirect(any: bool, calls: &ZendHashTable) -> PhpResult<bool> {
    let code = status(&cb(calls, "status", vec![])?)?;
    Ok(matches!(code, 201 | 301 | 302 | 303 | 307 | 308)
        && (any || cb(calls, "location", vec![])?.coerce_to_bool()))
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
