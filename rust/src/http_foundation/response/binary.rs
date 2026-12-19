mod prepare;
mod send;

use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::headers::{builtin, cb};
use super::{bytes, status};
use crate::registry::{copy, pending_exception};
use crate::values::{CheckedCall, Property};

#[php_function]
pub fn symfony_rust_http_binary_initialize(
    response: &Zval,
    file: &Zval,
    disposition: &Zval,
    etag: bool,
    modified: bool,
    public: bool,
) -> PhpResult {
    response.call_method("setFile", vec![file, disposition, &etag, &modified])?;
    pending_exception()?;
    if public {
        response.call_method("setPublic", vec![])?;
        pending_exception()?;
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_http_binary_file(
    response: &Zval,
    slots: &ZendHashTable,
    disposition: &Zval,
    etag: bool,
    modified: bool,
    calls: &ZendHashTable,
) -> PhpResult {
    let mut file = Property::at(slots, 0)?;
    let temporary = builtin("is_a", vec![file.value(), &"SplTempFileObject"])?.coerce_to_bool();
    if temporary {
        cb(calls, "temporary", vec![file.value()])?;
    } else {
        cb(calls, "temporary", vec![&Zval::null()])?;
    }
    pending_exception()?;
    if !builtin(
        "is_a",
        vec![
            file.value(),
            &"Symfony\\Component\\HttpFoundation\\File\\File",
        ],
    )?
    .coerce_to_bool()
    {
        let value = if builtin("is_a", vec![file.value(), &"SplFileInfo"])?.coerce_to_bool() {
            cb(calls, "info", vec![&!temporary])?
        } else {
            cb(calls, "path", vec![])?
        };
        file.set(value)?;
    }
    if !file
        .value()
        .call_method("isReadable", vec![])?
        .coerce_to_bool()
        && !temporary
    {
        cb(calls, "unreadable", vec![])?;
        pending_exception()?;
    }
    cb(calls, "publish", vec![])?;
    pending_exception()?;
    if etag {
        response.call_method("setAutoEtag", vec![])?;
        pending_exception()?;
    }
    if modified && !temporary {
        response.call_method("setAutoLastModified", vec![])?;
        pending_exception()?;
    }
    if disposition.coerce_to_bool() {
        response.call_method("setContentDisposition", vec![disposition])?;
        pending_exception()?;
    }
    Ok(())
}

#[php_function]
pub fn symfony_rust_http_binary_chunk(size: i64, calls: &ZendHashTable) -> PhpResult {
    if size < 1 {
        cb(calls, "invalid", vec![])?;
        pending_exception()?;
    }
    cb(calls, "write", vec![])?;
    pending_exception()
}

#[php_function]
pub fn symfony_rust_http_binary_modified(calls: &ZendHashTable) -> PhpResult {
    let source = if cb(calls, "temporary", vec![])?.coerce_to_bool() {
        "time"
    } else {
        "mtime"
    };
    let timestamp = cb(calls, source, vec![])?;
    cb(calls, "write", vec![&timestamp])?;
    pending_exception()
}

#[php_function]
pub fn symfony_rust_http_binary_disposition(
    slots: &ZendHashTable,
    calls: &ZendHashTable,
) -> PhpResult {
    let mut filename = Property::at(slots, 0)?;
    let mut fallback = Property::at(slots, 1)?;
    if bytes(filename.value())?.is_empty() {
        filename.set(cb(calls, "filename", vec![])?)?;
    }
    if bytes(fallback.value())?.is_empty()
        && (!cb(calls, "ascii", vec![])?.coerce_to_bool()
            || cb(calls, "percent", vec![])?.coerce_to_bool())
    {
        let encoding = cb(calls, "detect", vec![])?;
        let encoding = if encoding.coerce_to_bool() {
            copy(&encoding)
        } else {
            "8bit".into_zval(false)?
        };
        let length = status(&cb(calls, "length", vec![&encoding])?)?;
        for index in 0..length {
            let character = cb(calls, "char", vec![&index, &encoding])?;
            let value = bytes(&character)?;
            let replace = if value == b"%" {
                true
            } else {
                let first = match value.first() {
                    Some(value) => i64::from(*value),
                    None => status(&cb(calls, "ordinal", vec![&character])?)?,
                };
                !(32..=126).contains(&first)
            };
            let mut updated = bytes(fallback.value())?.to_vec();
            updated.extend_from_slice(if replace { b"_" } else { value });
            let mut result = Zval::null();
            result.set_binary(updated);
            fallback.set(result)?;
        }
    }
    let header = cb(calls, "make", vec![])?;
    cb(calls, "headers", vec![])?.call_method("set", vec![&"Content-Disposition", &header])?;
    pending_exception()
}

#[php_function]
pub fn symfony_rust_http_binary_content(content: &Zval, invalid: &Zval) -> PhpResult {
    if !content.dereference().is_null() {
        invalid.try_call(vec![])?;
        pending_exception()?;
    }
    Ok(())
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    send::register(prepare::register(module))
        .function(wrap_function!(symfony_rust_http_binary_initialize))
        .function(wrap_function!(symfony_rust_http_binary_file))
        .function(wrap_function!(symfony_rust_http_binary_chunk))
        .function(wrap_function!(symfony_rust_http_binary_modified))
        .function(wrap_function!(symfony_rust_http_binary_disposition))
        .function(wrap_function!(symfony_rust_http_binary_content))
}
