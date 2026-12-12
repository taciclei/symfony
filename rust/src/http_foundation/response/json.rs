use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::headers::{builtin, cb};
use super::{bytes, status};
use crate::registry::{copy, pending_exception};
use crate::values::CheckedCall;

#[php_function]
pub fn symfony_rust_http_json_initialize(raw: bool, calls: &ZendHashTable) -> PhpResult {
    if raw
        && !cb(calls, "value", vec![])?.dereference().is_string()
        && !cb(calls, "numeric", vec![])?.coerce_to_bool()
        && !builtin("is_a", vec![&cb(calls, "value", vec![])?, &"Stringable"])?.coerce_to_bool()
    {
        cb(calls, "invalid", vec![])?;
        pending_exception()?;
    }
    if cb(calls, "value", vec![])?.dereference().is_null() {
        cb(calls, "default", vec![])?;
        pending_exception()?;
    }
    cb(calls, if raw { "json" } else { "data" }, vec![])?;
    pending_exception()
}

#[php_function]
pub fn symfony_rust_http_json_callback(
    callback: &Zval,
    reserved: &ZendHashTable,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    if !callback.dereference().is_null() {
        for part in bytes(callback)?.split(|byte| *byte == b'.') {
            let mut value = Zval::null();
            value.set_binary(part.to_vec());
            if !cb(calls, "match", vec![&value])?.coerce_to_bool()
                || reserved.iter().any(|(_, word)| {
                    word.dereference()
                        .zend_str()
                        .is_some_and(|word| word.as_bytes() == part)
                })
            {
                return cb(calls, "invalid", vec![]);
            }
        }
    }
    cb(calls, "write", vec![])?;
    pending_exception()?;
    cb(calls, "update", vec![])
}

#[php_function]
pub fn symfony_rust_http_json_exception(error: &Zval) -> PhpResult<Zval> {
    if builtin("get_class", vec![error])?.str() == Some("Exception")
        && bytes(&error.call_method("getMessage", vec![])?)?.starts_with(b"Failed calling ")
    {
        let previous = error.call_method("getPrevious", vec![])?;
        if previous.coerce_to_bool() {
            return Ok(previous);
        }
    }
    Ok(copy(error))
}

#[php_function]
pub fn symfony_rust_http_json_data(
    throw_flag: i64,
    no_error: i64,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    if status(&cb(calls, "options", vec![])?)? & throw_flag == 0
        && status(&cb(calls, "error", vec![])?)? != no_error
    {
        return cb(calls, "invalid", vec![]);
    }
    cb(calls, "set", vec![])
}

#[php_function]
pub fn symfony_rust_http_json_update(calls: &ZendHashTable) -> PhpResult<Zval> {
    let jsonp = !cb(calls, "callback", vec![])?.dereference().is_null();
    if jsonp {
        cb(calls, "headers", vec![])?
            .call_method("set", vec![&"Content-Type", &"text/javascript"])?;
        pending_exception()?;
    } else if !cb(calls, "headers", vec![])?
        .call_method("has", vec![&"Content-Type"])?
        .coerce_to_bool()
        || cb(calls, "headers", vec![])?
            .call_method("get", vec![&"Content-Type"])?
            .str()
            == Some("text/javascript")
    {
        cb(calls, "headers", vec![])?
            .call_method("set", vec![&"Content-Type", &"application/json"])?;
        pending_exception()?;
    }
    cb(calls, if jsonp { "jsonp" } else { "data" }, vec![])
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_http_json_initialize))
        .function(wrap_function!(symfony_rust_http_json_callback))
        .function(wrap_function!(symfony_rust_http_json_exception))
        .function(wrap_function!(symfony_rust_http_json_data))
        .function(wrap_function!(symfony_rust_http_json_update))
}
