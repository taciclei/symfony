use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::headers::{builtin, cb};
use crate::registry::{copy, pending_exception};
use crate::values::CheckedCall;

mod cookies;
mod direct;
mod fields;

fn bytes(value: &Zval) -> PhpResult<&[u8]> {
    value
        .dereference()
        .zend_str()
        .map(|value| value.as_bytes())
        .ok_or_else(|| PhpException::from("Expected a rendered request string."))
}

#[php_function]
pub fn symfony_rust_request_render(request: &Zval, calls: &ZendHashTable) -> PhpResult<Zval> {
    cb(calls, "content", vec![])?;
    let mut values = cb(calls, "cookies", vec![])?;
    let mut cookies = Vec::new();
    {
        let cursor = crate::OwnedIterator(
            values
                .traversable()
                .ok_or_else(|| PhpException::from("Missing cookie iterator."))?,
        );
        if !cursor.0.rewind() {
            return Err(PhpException::from("Unable to rewind the cookie iterator."));
        }
        while cursor.0.valid() {
            let key = cursor
                .0
                .get_current_key()
                .ok_or_else(|| PhpException::from("Missing cookie key."))?;
            let value = copy(
                cursor
                    .0
                    .get_current_data()
                    .ok_or_else(|| PhpException::from("Missing cookie value."))?,
            );
            cb(calls, "row", vec![&key, &value])?;
            pending_exception()?;
            let cookie = cb(
                calls,
                if value.is_array() { "encode" } else { "scalar" },
                vec![],
            )?;
            cookies.push(bytes(&cookie)?.to_vec());
            if !cursor.0.move_forward() {
                return Err(PhpException::from("Unable to advance the cookie iterator."));
            }
        }
        pending_exception()?;
    }
    drop(values);
    pending_exception()?;

    let method = request.call_method("getMethod", vec![])?;
    let uri = request.call_method("getRequestUri", vec![])?;
    let protocol = cb(calls, "protocol", vec![])?;
    let line = builtin("sprintf", vec![&"%s %s %s", &method, &uri, &protocol])?;
    drop(protocol);
    pending_exception()?;
    let mut result = bytes(&line)?.to_vec();
    result.extend_from_slice(b"\r\n");
    result.extend_from_slice(bytes(&cb(calls, "headers", vec![])?)?);
    if !cookies.is_empty() {
        result.extend_from_slice(b"Cookie: ");
        for (index, cookie) in cookies.iter().enumerate() {
            if index > 0 {
                result.extend_from_slice(b"; ");
            }
            result.extend_from_slice(cookie);
        }
        result.extend_from_slice(b"\r\n");
    }
    result.extend_from_slice(b"\r\n");
    result.extend_from_slice(bytes(&cb(calls, "body", vec![])?)?);
    let mut value = Zval::null();
    value.set_binary(result);
    Ok(value)
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module.function(wrap_function!(symfony_rust_request_render))
}
