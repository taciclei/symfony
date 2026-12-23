mod callback;
mod json;
mod sse;
mod walk;

pub(in crate::http_foundation) use json::reset_json_bindings;

use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::headers::{builtin, cb};
use super::status;
use crate::registry::{copy, pending_exception};
use crate::values::{CheckedCall, Property};

#[php_function]
pub fn symfony_rust_http_stream_initialize(
    response: &Zval,
    value: &Zval,
    calls: &ZendHashTable,
) -> PhpResult {
    if builtin("is_callable", vec![value])?.coerce_to_bool() {
        response.call_method("setCallback", vec![value])?;
        pending_exception()?;
    } else if value.coerce_to_bool() {
        response.call_method("setChunks", vec![value])?;
        pending_exception()?;
    }
    cb(calls, "reset", vec![])?;
    pending_exception()
}

#[php_function]
pub fn symfony_rust_http_stream_headers(code: &Zval, calls: &ZendHashTable) -> PhpResult<Zval> {
    if cb(calls, "sent", vec![])?.coerce_to_bool() {
        return cb(calls, "self", vec![]);
    }
    if code.dereference().is_null() || !(100..200).contains(&status(code)?) {
        cb(calls, "mark", vec![])?;
        pending_exception()?;
    }
    cb(calls, "parent", vec![])
}

#[php_function]
pub fn symfony_rust_http_stream_content(calls: &ZendHashTable) -> PhpResult {
    if cb(calls, "sent", vec![])?.coerce_to_bool() {
        return Ok(());
    }
    cb(calls, "mark", vec![])?;
    pending_exception()?;
    if !cb(calls, "present", vec![])?.coerce_to_bool() {
        cb(calls, "invalid", vec![])?;
        pending_exception()?;
    }
    cb(calls, "invoke", vec![])?;
    pending_exception()
}

#[php_function]
pub fn symfony_rust_http_stream_set_content(content: &Zval, calls: &ZendHashTable) -> PhpResult {
    if !content.dereference().is_null() {
        cb(calls, "invalid", vec![])?;
        pending_exception()?;
    }
    cb(calls, "mark", vec![])?;
    pending_exception()
}

#[php_function]
pub fn symfony_rust_http_stream_chunks(slots: &ZendHashTable, calls: &ZendHashTable) -> PhpResult {
    let values = copy(&cb(calls, "values", vec![])?);
    let mut item = Property::at(slots, 0)?;
    walk::each(&values, &mut item, None, |_, _| {
        cb(calls, "emit", vec![])?;
        pending_exception()?;
        cb(calls, "flush", vec![])?;
        pending_exception()
    })?;
    drop(values);
    pending_exception()
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    json::register(sse::register(module))
        .function(wrap_function!(symfony_rust_http_stream_initialize))
        .function(wrap_function!(symfony_rust_http_stream_headers))
        .function(wrap_function!(symfony_rust_http_stream_content))
        .function(wrap_function!(symfony_rust_http_stream_set_content))
        .function(wrap_function!(symfony_rust_http_stream_chunks))
}
