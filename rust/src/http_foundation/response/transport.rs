mod headers;

use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::headers::{builtin, cb};
use super::status;
use crate::registry::{copy, pending_exception};
use crate::subscriber::read;
use crate::values::{CheckedCall, Property};

fn console(sapi: &str) -> bool {
    matches!(sapi, "cli" | "phpdbg" | "embed")
}

#[php_function]
pub fn symfony_rust_http_response_send(
    response: &Zval,
    flush: bool,
    sapi: &str,
    calls: &ZendHashTable,
) -> PhpResult {
    response.call_method("sendHeaders", vec![])?;
    pending_exception()?;
    response.call_method("sendContent", vec![])?;
    pending_exception()?;
    if !flush {
        return Ok(());
    }
    if builtin("function_exists", vec![&"fastcgi_finish_request"])?.coerce_to_bool() {
        cb(calls, "fastcgi", vec![])?;
    } else if builtin("function_exists", vec![&"litespeed_finish_request"])?.coerce_to_bool() {
        cb(calls, "litespeed", vec![])?;
    } else if !console(sapi) {
        cb(calls, "close", vec![])?;
        pending_exception()?;
        cb(calls, "flush", vec![])?;
    }
    pending_exception()
}

fn eligible(row: &Zval, flags: i64, calls: &ZendHashTable) -> PhpResult<bool> {
    let Some(row) = row.dereference().array() else {
        return Ok(cb(calls, "eligible", vec![])?.coerce_to_bool());
    };
    if let Some(value) = row
        .get("del")
        .filter(|value| !value.dereference().is_null())
    {
        return Ok(value.coerce_to_bool());
    }
    match row
        .get("flags")
        .filter(|value| !value.dereference().is_null())
    {
        None => Ok(true),
        Some(value) => match value.dereference().long() {
            Some(value) => Ok(value & flags == flags),
            None => Ok(cb(calls, "eligible", vec![])?.coerce_to_bool()),
        },
    }
}

#[php_function]
pub fn symfony_rust_http_response_close_buffers(
    target: i64,
    flags: i64,
    slots: &ZendHashTable,
    calls: &ZendHashTable,
) -> PhpResult {
    let snapshot = copy(&cb(calls, "status", vec![])?);
    let mut level = if let Some(values) = snapshot.array() {
        values.len() as i64
    } else {
        status(&builtin("count", vec![&snapshot])?)?
    };
    let mut row = Property::at(slots, 0)?;
    loop {
        let previous = level;
        level -= 1;
        if previous <= target {
            break;
        }
        row.set(copy(&read(&snapshot, level.into_zval(false)?, false)?))?;
        if !row.value().coerce_to_bool() || !eligible(row.value(), flags, calls)? {
            break;
        }
        cb(calls, "end", vec![])?;
        pending_exception()?;
    }
    Ok(())
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    headers::register(module)
        .function(wrap_function!(symfony_rust_http_response_send))
        .function(wrap_function!(symfony_rust_http_response_close_buffers))
}
