use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::super::headers::cb;
use super::super::bytes;
use super::walk;
use crate::registry::{array, copy, pending_exception};
use crate::values::{CheckedCall, Property};

fn positive(value: &Zval) -> bool {
    value.dereference().long().is_some_and(|value| value > 0)
}

#[php_function]
pub fn symfony_rust_http_sse_headers(headers: &Zval) -> PhpResult<Zval> {
    let mut headers = copy(headers);
    for (name, value) in [
        ("Connection", "keep-alive"),
        ("Content-Type", "text/event-stream"),
        (
            "Cache-Control",
            "private, no-cache, no-store, must-revalidate, max-age=0",
        ),
        ("X-Accel-Buffering", "no"),
        ("Incremental", "?1"),
        ("Pragma", "no-cache"),
        ("Expires", "0"),
    ] {
        if array(&headers)?.get(name).is_none() {
            crate::listener_array(&mut headers)?.insert(name, value.into_zval(false)?)?;
        }
    }
    Ok(headers)
}

#[php_function]
pub fn symfony_rust_http_sse_callback(calls: &ZendHashTable) -> PhpResult<Zval> {
    let operation = if cb(calls, "present", vec![])?.coerce_to_bool() {
        "parent"
    } else {
        "wrap"
    };
    cb(calls, operation, vec![])
}

#[php_function]
pub fn symfony_rust_http_sse_events(slots: &ZendHashTable, calls: &ZendHashTable) -> PhpResult {
    if !cb(calls, "iterable", vec![])?.coerce_to_bool() {
        return Ok(());
    }
    let values = copy(&cb(calls, "values", vec![])?);
    let mut event = Property::at(slots, 0)?;
    walk::each_until(&values, &mut event, None, |_, _| {
        cb(calls, "send", vec![])?;
        pending_exception()?;
        Ok(!cb(calls, "aborted", vec![])?.coerce_to_bool())
    })?;
    drop(values);
    pending_exception()
}

#[php_function]
pub fn symfony_rust_http_sse_send(
    event: &Zval,
    sapi: &str,
    slots: &ZendHashTable,
    calls: &ZendHashTable,
) -> PhpResult {
    let retry = event.call_method("getRetry", vec![])?;
    if positive(&retry) {
        cb(calls, "remember", vec![&retry])?;
        pending_exception()?;
    } else if positive(&cb(calls, "retry", vec![])?)
        && cb(calls, "retry", vec![])?.dereference().long()
            != cb(calls, "last", vec![])?.dereference().long()
    {
        let retry = cb(calls, "retry", vec![])?;
        cb(calls, "remember", vec![&retry])?;
        pending_exception()?;
        event.call_method("setRetry", vec![&retry])?;
        pending_exception()?;
    }
    let mut part = Property::at(slots, 0)?;
    walk::each(event, &mut part, None, |_, _| {
        cb(calls, "emit", vec![])?;
        pending_exception()?;
        if !matches!(sapi, "cli" | "phpdbg" | "embed") {
            cb(calls, "close", vec![])?;
            pending_exception()?;
            cb(calls, "flush", vec![])?;
            pending_exception()?;
        }
        Ok(())
    })
}

#[php_function]
pub fn symfony_rust_http_sse_head(calls: &ZendHashTable) -> PhpResult<Zval> {
    let mut head = Vec::new();
    for (name, prefix) in [
        ("comment", ": "),
        ("id", "id: "),
        ("retry", "retry: "),
        ("type", "event: "),
    ] {
        let value = cb(calls, name, vec![])?;
        if if name == "retry" {
            !positive(&value)
        } else {
            !value.coerce_to_bool()
        } {
            continue;
        }
        let value = cb(calls, name, vec![])?;
        if name == "comment" {
            head.extend_from_slice(bytes(&cb(calls, "field", vec![&value])?)?);
        } else {
            head.extend_from_slice(prefix.as_bytes());
            if name == "retry" {
                head.extend_from_slice(super::super::status(&value)?.to_string().as_bytes());
            } else {
                head.extend_from_slice(bytes(&cb(calls, "line", vec![&value])?)?);
            }
            head.push(b'\n');
        }
    }
    let mut result = Zval::null();
    result.set_binary(head);
    Ok(result)
}

#[php_function]
pub fn symfony_rust_http_sse_data(calls: &ZendHashTable) -> PhpResult<i64> {
    Ok(if cb(calls, "iterable", vec![])?.coerce_to_bool() {
        1
    } else if !cb(calls, "value", vec![])?
        .dereference()
        .zend_str()
        .is_some_and(|value| value.as_bytes().is_empty())
    {
        2
    } else {
        0
    })
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_http_sse_headers))
        .function(wrap_function!(symfony_rust_http_sse_callback))
        .function(wrap_function!(symfony_rust_http_sse_events))
        .function(wrap_function!(symfony_rust_http_sse_send))
        .function(wrap_function!(symfony_rust_http_sse_head))
        .function(wrap_function!(symfony_rust_http_sse_data))
}
