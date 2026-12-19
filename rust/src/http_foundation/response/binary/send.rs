use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::super::headers::cb;
use super::super::bytes;
use super::prepare::{arithmetic, compare};
use crate::registry::{copy, pending_exception};
use crate::values::{CheckedCall, Property};

#[php_function]
pub fn symfony_rust_http_binary_send(
    response: &Zval,
    slots: &ZendHashTable,
    calls: &ZendHashTable,
) -> PhpResult {
    if !response
        .call_method("isSuccessful", vec![])?
        .coerce_to_bool()
        || cb(calls, "maximum", vec![])?.dereference().long() == Some(0)
    {
        return Ok(());
    }
    cb(calls, "out", vec![])?;
    pending_exception()?;
    let temporary = cb(calls, "temporary", vec![])?.coerce_to_bool();
    pending_exception()?;
    cb(calls, if temporary { "rewind" } else { "open" }, vec![])?;
    pending_exception()?;
    cb(calls, "ignore", vec![])?;
    pending_exception()?;
    if cb(calls, "offset", vec![])?.dereference().long() != Some(0) {
        cb(calls, "seek", vec![])?;
        pending_exception()?;
    }
    let mut length = Property::at(slots, 0)?;
    let mut read = Property::at(slots, 1)?;
    let mut data = Property::at(slots, 2)?;
    length.set(copy(&cb(calls, "maximum", vec![])?))?;
    let zero = 0_i64.into_zval(false)?;
    'reading: while length.value().coerce_to_bool() && !cb(calls, "eof", vec![])?.coerce_to_bool() {
        let chunk = cb(calls, "chunk", vec![])?;
        let size = if compare(calls, "gt", length.value(), &chunk)?
            || compare(calls, "lt", length.value(), &zero)?
        {
            copy(&cb(calls, "chunk", vec![])?)
        } else {
            copy(length.value())
        };
        read.set(size)?;
        data.set(copy(&cb(calls, "read", vec![])?))?;
        if data.value().dereference().is_false() {
            break;
        }
        while !bytes(data.value())?.is_empty() {
            read.set(copy(&cb(calls, "write", vec![])?))?;
            if read.value().dereference().is_false()
                || cb(calls, "aborted", vec![])?.coerce_to_bool()
            {
                break 'reading;
            }
            if compare(calls, "gt", length.value(), &zero)? {
                length.set(arithmetic(calls, "sub", length.value(), read.value())?)?;
            }
            data.set(copy(&cb(calls, "slice", vec![])?))?;
        }
    }
    cb(calls, "close", vec![])?;
    pending_exception()
}

#[php_function]
pub fn symfony_rust_http_binary_delete(calls: &ZendHashTable) -> PhpResult {
    if cb(calls, "temporary_null", vec![])?.coerce_to_bool()
        && cb(calls, "enabled", vec![])?.coerce_to_bool()
        && cb(calls, "exists", vec![])?.coerce_to_bool()
    {
        cb(calls, "unlink", vec![])?;
        pending_exception()?;
    }
    Ok(())
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_http_binary_send))
        .function(wrap_function!(symfony_rust_http_binary_delete))
}
