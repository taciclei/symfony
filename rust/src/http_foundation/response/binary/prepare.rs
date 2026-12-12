use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::super::headers::{builtin, cb};
use super::super::bytes;
use crate::registry::{array, copy, pending_exception};
use crate::values::{CheckedCall, Property};

fn empty_string(value: &Zval) -> bool {
    value
        .dereference()
        .zend_str()
        .is_some_and(|value| value.as_bytes().is_empty())
}

pub(super) fn compare(
    calls: &ZendHashTable,
    operation: &str,
    left: &Zval,
    right: &Zval,
) -> PhpResult<bool> {
    if let (Some(left), Some(right)) = (left.dereference().long(), right.dereference().long()) {
        return Ok(match operation {
            "lt" => left < right,
            "le" => left <= right,
            "gt" => left > right,
            _ => return Err(PhpException::from("Unknown binary response comparison.")),
        });
    }
    Ok(cb(calls, operation, vec![left, right])?.coerce_to_bool())
}

pub(super) fn arithmetic(
    calls: &ZendHashTable,
    operation: &str,
    left: &Zval,
    right: &Zval,
) -> PhpResult<Zval> {
    if let (Some(left), Some(right)) = (left.dereference().long(), right.dereference().long()) {
        let value = match operation {
            "sub" => left.checked_sub(right),
            "add" => left.checked_add(right),
            _ => return Err(PhpException::from("Unknown binary response arithmetic.")),
        };
        if let Some(value) = value {
            return Ok(value.into_zval(false)?);
        }
    }
    cb(calls, operation, vec![left, right])
}

fn extremum(calls: &ZendHashTable, operation: &str, left: &Zval, right: &Zval) -> PhpResult<Zval> {
    if let (Some(left), Some(right)) = (left.dereference().long(), right.dereference().long()) {
        return Ok(if operation == "min" {
            left.min(right)
        } else {
            left.max(right)
        }
        .into_zval(false)?);
    }
    cb(calls, operation, vec![left, right])
}

fn has(calls: &ZendHashTable, headers: &str, name: &str) -> PhpResult<bool> {
    Ok(cb(calls, headers, vec![])?
        .call_method("has", vec![&name])?
        .coerce_to_bool())
}

fn get(calls: &ZendHashTable, name: &str) -> PhpResult<Zval> {
    cb(calls, "request_headers", vec![])?.call_method("get", vec![&name])
}

fn set(calls: &ZendHashTable, name: &str, value: &Zval) -> PhpResult {
    cb(calls, "headers", vec![])?.call_method("set", vec![&name, value])?;
    pending_exception()
}

fn sendfile(
    kind: &str,
    path: &mut Property,
    part: &mut Property,
    calls: &ZendHashTable,
) -> PhpResult {
    path.set(copy(&cb(calls, "realpath", vec![])?))?;
    if path.value().dereference().is_false() {
        path.set(copy(&cb(calls, "pathname", vec![])?))?;
    }
    if kind == "X-Accel-Redirect" {
        if !has(calls, "request_headers", "X-Accel-Mapping")? {
            cb(calls, "missing_mapping", vec![])?;
            pending_exception()?;
        }
        let parts = copy(&cb(calls, "mappings", vec![])?);
        for (_, value) in array(&parts)?.iter() {
            part.set(copy(value))?;
            cb(calls, "unpack", vec![])?;
            pending_exception()?;
            if cb(calls, "prefix", vec![])?.coerce_to_bool() {
                cb(calls, "mapped", vec![])?;
                pending_exception()?;
                // Capture the receiver before the URL codec, as in the method call expression.
                let headers = cb(calls, "headers", vec![])?;
                headers.call_method("set", vec![&kind, &cb(calls, "accel", vec![])?])?;
                drop(headers);
                pending_exception()?;
                cb(calls, "maxlen", vec![&0_i64])?;
                pending_exception()?;
                break;
            }
        }
    } else {
        let headers = cb(calls, "headers", vec![])?;
        headers.call_method("set", vec![&kind, &cb(calls, "sendfile", vec![])?])?;
        drop(headers);
        pending_exception()?;
        cb(calls, "maxlen", vec![&0_i64])?;
        pending_exception()?;
    }
    Ok(())
}

fn range(
    response: &Zval,
    size: &Property,
    start: &mut Property,
    end: &mut Property,
    calls: &ZendHashTable,
) -> PhpResult {
    if has(calls, "request_headers", "If-Range")?
        && !cb(calls, "if_range", vec![])?.coerce_to_bool()
    {
        return Ok(());
    }
    if !cb(calls, "parse_range", vec![])?.coerce_to_bool()
        || (empty_string(&cb(calls, "start", vec![])?) && empty_string(&cb(calls, "end", vec![])?))
    {
        return Ok(());
    }
    start.set(copy(&cb(calls, "start", vec![])?))?;
    end.set(copy(&cb(calls, "end", vec![])?))?;
    let zero = 0_i64.into_zval(false)?;
    let one = 1_i64.into_zval(false)?;
    end.set(if empty_string(end.value()) {
        arithmetic(calls, "sub", size.value(), &one)?
    } else {
        builtin("intval", vec![end.value()])?
    })?;
    if empty_string(start.value()) {
        let suffix = arithmetic(calls, "sub", size.value(), end.value())?;
        start.set(extremum(calls, "max", &zero, &suffix)?)?;
        end.set(arithmetic(calls, "sub", size.value(), &one)?)?;
    } else {
        start.set(builtin("intval", vec![start.value()])?)?;
    }
    if compare(calls, "le", start.value(), end.value())? {
        let last = arithmetic(calls, "sub", size.value(), &one)?;
        end.set(extremum(calls, "min", end.value(), &last)?)?;
        if compare(calls, "lt", start.value(), &zero)?
            || compare(calls, "gt", start.value(), end.value())?
        {
            response.call_method("setStatusCode", vec![&416_i64])?;
            pending_exception()?;
            cb(calls, "unsatisfied", vec![])?;
            pending_exception()?;
        } else {
            let maximum = if compare(calls, "lt", end.value(), size.value())? {
                arithmetic(
                    calls,
                    "add",
                    &arithmetic(calls, "sub", end.value(), start.value())?,
                    &one,
                )?
            } else {
                (-1_i64).into_zval(false)?
            };
            cb(calls, "maxlen", vec![&maximum])?;
            pending_exception()?;
            cb(calls, "offset", vec![start.value()])?;
            pending_exception()?;
            response.call_method("setStatusCode", vec![&206_i64])?;
            pending_exception()?;
            cb(calls, "partial", vec![])?;
            pending_exception()?;
            let headers = cb(calls, "headers", vec![])?;
            let length = arithmetic(
                calls,
                "add",
                &arithmetic(calls, "sub", end.value(), start.value())?,
                &one,
            )?;
            headers.call_method("set", vec![&"Content-Length", &length])?;
            drop(headers);
            pending_exception()?;
        }
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_http_binary_prepare(
    response: &Zval,
    request: &Zval,
    slots: &ZendHashTable,
    calls: &ZendHashTable,
) -> PhpResult {
    if !response
        .call_method("isSuccessful", vec![])?
        .coerce_to_bool()
        || response.call_method("isEmpty", vec![])?.coerce_to_bool()
    {
        cb(calls, "parent", vec![])?;
        pending_exception()?;
        cb(calls, "maxlen", vec![&0_i64])?;
        return pending_exception();
    }
    if !has(calls, "headers", "Content-Type")? {
        let mime = if cb(calls, "temporary", vec![])?.coerce_to_bool() {
            Zval::null()
        } else {
            cb(calls, "mime", vec![])?
        };
        set(
            calls,
            "Content-Type",
            &if mime.coerce_to_bool() {
                mime
            } else {
                "application/octet-stream".into_zval(false)?
            },
        )?;
    }
    cb(calls, "parent", vec![])?;
    pending_exception()?;
    cb(calls, "offset", vec![&0_i64])?;
    pending_exception()?;
    cb(calls, "maxlen", vec![&-1_i64])?;
    pending_exception()?;
    let mut size = Property::at(slots, 0)?;
    if cb(calls, "temporary", vec![])?.coerce_to_bool() {
        size.set(copy(&cb(calls, "stat", vec![])?))?;
    } else {
        size.set(copy(&cb(calls, "size", vec![])?))?;
        if size.value().dereference().is_false() {
            return Ok(());
        }
    }
    cb(calls, "headers", vec![])?.call_method("remove", vec![&"Transfer-Encoding"])?;
    pending_exception()?;
    set(calls, "Content-Length", size.value())?;
    if !has(calls, "headers", "Accept-Ranges")? {
        let headers = cb(calls, "headers", vec![])?;
        let safe = request
            .call_method("isMethodSafe", vec![])?
            .coerce_to_bool();
        headers.call_method(
            "set",
            vec![&"Accept-Ranges", &if safe { "bytes" } else { "none" }],
        )?;
        drop(headers);
        pending_exception()?;
    }
    let kind = if cb(calls, "trust", vec![])?.coerce_to_bool() {
        get(calls, "X-Sendfile-Type")?
    } else {
        Zval::null()
    };
    let normalized = if kind.dereference().is_null() {
        Vec::new()
    } else {
        bytes(&kind)?.to_ascii_lowercase()
    };
    let kind = match normalized.as_slice() {
        b"x-sendfile" => Some("X-Sendfile"),
        b"x-accel-redirect" => Some("X-Accel-Redirect"),
        b"x-lighttpd-send-file" => Some("X-LIGHTTPD-send-file"),
        _ => None,
    };
    if let Some(kind) = kind {
        sendfile(
            kind,
            &mut Property::at(slots, 1)?,
            &mut Property::at(slots, 2)?,
            calls,
        )?;
    } else if has(calls, "request_headers", "Range")?
        && request
            .call_method("isMethod", vec![&"GET"])?
            .coerce_to_bool()
    {
        range(
            response,
            &size,
            &mut Property::at(slots, 3)?,
            &mut Property::at(slots, 4)?,
            calls,
        )?;
    }
    if request
        .call_method("isMethod", vec![&"HEAD"])?
        .coerce_to_bool()
    {
        cb(calls, "maxlen", vec![&0_i64])?;
        pending_exception()?;
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_http_binary_if_range(
    response: &Zval,
    header: &Zval,
    slots: &ZendHashTable,
    calls: &ZendHashTable,
) -> PhpResult<bool> {
    if response
        .call_method("getEtag", vec![])?
        .dereference()
        .is_identical(header.dereference())
    {
        return Ok(true);
    }
    let mut date = Property::at(slots, 0)?;
    date.set(copy(&response.call_method("getLastModified", vec![])?))?;
    if date.value().dereference().is_null() {
        return Ok(false);
    }
    Ok(cb(calls, "format", vec![])?
        .dereference()
        .is_identical(header.dereference()))
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_http_binary_prepare))
        .function(wrap_function!(symfony_rust_http_binary_if_range))
}
