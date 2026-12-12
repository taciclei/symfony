use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::super::super::headers::{builtin, cb};
use super::super::bytes;
use super::walk;
use crate::registry::{array, copy, key_value, pending_exception};
use crate::subscriber::read;
use crate::values::{CheckedCall, Property};

#[php_function]
pub fn symfony_rust_http_stream_json_type(headers: &Zval) -> PhpResult {
    if !headers
        .try_call(vec![])?
        .call_method("get", vec![&"Content-Type"])?
        .coerce_to_bool()
    {
        headers
            .try_call(vec![])?
            .call_method("set", vec![&"Content-Type", &"application/json"])?;
    }
    pending_exception()
}

#[php_function]
pub fn symfony_rust_http_stream_json_start(
    options: i64,
    throw_flag: i64,
    numeric_flag: i64,
    stream: &Zval,
) -> PhpResult {
    let options = options | throw_flag;
    stream.try_call(vec![&options, &(options & !numeric_flag)])?;
    pending_exception()
}

#[php_function]
pub fn symfony_rust_http_stream_json_data(data: &Zval, calls: &ZendHashTable) -> PhpResult {
    let operation = if data.dereference().is_array() {
        "array"
    } else if cb(calls, "iterable", vec![])?.coerce_to_bool()
        && !builtin("is_a", vec![data, &"JsonSerializable"])?.coerce_to_bool()
    {
        "iterate"
    } else {
        "encode"
    };
    cb(calls, operation, vec![])?;
    pending_exception()
}

#[php_function]
pub fn symfony_rust_http_stream_json_leaf(
    key: &Zval,
    placeholder: &str,
    slots: &ZendHashTable,
    calls: &ZendHashTable,
) -> PhpResult {
    let mut item = Property::at(slots, 0)?;
    if key.dereference().str() == Some(placeholder) {
        cb(calls, "key", vec![])?;
        pending_exception()?;
    }
    if item.value().dereference().is_object() {
        cb(calls, "item", vec![])?;
        pending_exception()?;
        item.set(placeholder.into_zval(false)?)?;
    } else if item.value().dereference().str() == Some(placeholder) {
        cb(calls, "item", vec![])?;
        pending_exception()?;
    }
    Ok(())
}

fn parts(encoded: &Zval, placeholder: &str) -> PhpResult<Zval> {
    let delimiter = format!("\"{placeholder}\"").into_bytes();
    let mut rest = bytes(encoded)?;
    let mut result = Zval::new_array();
    while let Some(index) = rest
        .windows(delimiter.len())
        .position(|value| value == delimiter)
    {
        let mut part = Zval::null();
        part.set_binary(rest[..index].to_vec());
        crate::listener_array(&mut result)?.push(part)?;
        rest = &rest[index + delimiter.len()..];
    }
    let mut part = Zval::null();
    part.set_binary(rest.to_vec());
    crate::listener_array(&mut result)?.push(part)?;
    Ok(result)
}

#[php_function]
pub fn symfony_rust_http_stream_json_array(
    placeholder: &str,
    slots: &ZendHashTable,
    calls: &ZendHashTable,
) -> PhpResult {
    let pieces = parts(&cb(calls, "encode", vec![])?, placeholder)?;
    let generators = copy(&cb(calls, "generators", vec![])?);
    let mut current = Property::at(slots, 0)?;
    for (index, generator) in array(&generators)?.iter() {
        current.set(copy(generator))?;
        let part = read(&pieces, key_value(index)?, false)?;
        cb(calls, "emit", vec![&part])?;
        pending_exception()?;
        cb(calls, "stream", vec![])?;
        pending_exception()?;
    }
    drop(generators);
    pending_exception()?;
    let last = (array(&pieces)?.len() as i64 - 1).into_zval(false)?;
    cb(calls, "emit", vec![&read(&pieces, last, false)?])?;
    pending_exception()
}

#[php_function]
pub fn symfony_rust_http_stream_json_iterable(
    iterable: &Zval,
    slots: &ZendHashTable,
    calls: &ZendHashTable,
) -> PhpResult {
    let mut item = Property::at(slots, 0)?;
    let mut key = Property::at(slots, 1)?;
    let mut first = true;
    let mut map = false;
    walk::each(iterable, &mut item, Some(&mut key), |_, key| {
        if first {
            first = false;
            map = key
                .ok_or_else(|| PhpException::from("Missing stream key."))?
                .value()
                .dereference()
                .long()
                != Some(0);
            cb(calls, "emit", vec![&if map { "{" } else { "[" }])?;
        } else {
            cb(calls, "emit", vec![&","])?;
        }
        pending_exception()?;
        if map {
            cb(calls, "key", vec![])?;
            pending_exception()?;
        }
        cb(calls, "stream", vec![])?;
        pending_exception()
    })?;
    if first {
        cb(calls, "emit", vec![&"["])?;
        pending_exception()?;
    }
    cb(calls, "emit", vec![&if map { "}" } else { "]" }])?;
    pending_exception()
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_http_stream_json_type))
        .function(wrap_function!(symfony_rust_http_stream_json_start))
        .function(wrap_function!(symfony_rust_http_stream_json_data))
        .function(wrap_function!(symfony_rust_http_stream_json_leaf))
        .function(wrap_function!(symfony_rust_http_stream_json_array))
        .function(wrap_function!(symfony_rust_http_stream_json_iterable))
}
