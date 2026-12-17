mod group;
mod plain;
mod query;

use super::headers::{builtin, cb, put, text};
use crate::registry::{array, copy, key_value, pending_exception};
use crate::values::Property;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

fn bytes(value: &Zval) -> PhpResult<&[u8]> {
    value
        .dereference()
        .zend_str()
        .map(|value| value.as_bytes())
        .ok_or_else(|| PhpException::from("Expected a header utility string."))
}
fn binary(value: Vec<u8>) -> Zval {
    let mut result = Zval::null();
    result.set_binary(value);
    result
}
fn push(values: &mut Zval, value: Zval) -> PhpResult {
    crate::listener_array(values)?.push(value)?;
    Ok(())
}

#[php_function]
pub fn symfony_rust_header_utils_split(
    separators: &Zval,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    if bytes(separators)?.is_empty() {
        cb(calls, "invalid", vec![])?;
        pending_exception()?;
    }
    cb(calls, "scan", vec![])?;
    pending_exception()?;
    cb(calls, "group", vec![])
}

#[php_function]
pub fn symfony_rust_header_utils_combine(
    parts: &Zval,
    slots: &ZendHashTable,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    let mut assoc = Property::at(slots, 0)?;
    let mut part = Property::at(slots, 1)?;
    let mut name = Property::at(slots, 2)?;
    let mut value = Property::at(slots, 3)?;
    for (_, item) in array(parts)?.iter() {
        part.set(copy(item))?;
        name.set(copy(&cb(calls, "name", vec![])?))?;
        value.set(copy(&cb(calls, "value", vec![])?))?;
        put(assoc.value_mut(), name.value(), value.value())?;
    }
    Ok(copy(assoc.value()))
}

#[php_function]
pub fn symfony_rust_header_utils_render(
    assoc: &Zval,
    separator: &Zval,
    slots: &ZendHashTable,
    quote: &Zval,
) -> PhpResult<Zval> {
    let mut value = Property::at(slots, 0)?;
    let mut name = Property::at(slots, 1)?;
    let mut output = Vec::new();
    let mut first = true;
    for (key, item) in array(assoc)?.iter() {
        value.set(copy(item))?;
        name.set(key_value(key)?)?;
        if first {
            first = false;
        } else {
            output.extend_from_slice(bytes(separator)?);
            output.push(b' ');
        }
        output.extend_from_slice(bytes(&builtin("strval", vec![name.value()])?)?);
        if !value.value().dereference().is_true() {
            output.push(b'=');
            output.extend_from_slice(bytes(&quote.try_call(vec![])?)?);
            pending_exception()?;
        }
    }
    Ok(binary(output))
}

#[php_function]
pub fn symfony_rust_header_utils_quote(value: &Zval, calls: &ZendHashTable) -> PhpResult<Zval> {
    if cb(calls, "match", vec![])?.coerce_to_bool() {
        return Ok(copy(value));
    }
    let escaped = cb(calls, "escape", vec![])?;
    let mut output = vec![b'"'];
    output.extend_from_slice(bytes(&escaped)?);
    output.push(b'"');
    Ok(binary(output))
}

#[php_function]
pub fn symfony_rust_header_utils_disposition(
    disposition: &Zval,
    filename: &Zval,
    slots: &ZendHashTable,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    if !matches!(bytes(disposition)?, b"inline" | b"attachment") {
        cb(calls, "invalid", vec![])?;
        pending_exception()?;
    }
    let mut fallback = Property::at(slots, 0)?;
    if bytes(fallback.value())?.is_empty() {
        fallback.set(copy(filename))?;
    }
    if !cb(calls, "ascii", vec![])?.coerce_to_bool() {
        cb(calls, "invalid_ascii", vec![])?;
        pending_exception()?;
    }
    if bytes(fallback.value())?.contains(&b'%') {
        cb(calls, "percent", vec![])?;
        pending_exception()?;
    }
    if bytes(filename)?
        .iter()
        .chain(bytes(fallback.value())?)
        .any(|byte| matches!(byte, b'/' | b'\\'))
    {
        cb(calls, "path", vec![])?;
        pending_exception()?;
    }
    let mut params = Zval::new_array();
    put(&mut params, &text("filename")?, fallback.value())?;
    if bytes(filename)? != bytes(fallback.value())? {
        let mut extended = b"utf-8''".to_vec();
        extended.extend_from_slice(bytes(&cb(calls, "encode", vec![])?)?);
        put(&mut params, &text("filename*")?, &binary(extended))?;
    }
    let mut result = bytes(disposition)?.to_vec();
    result.extend_from_slice(b"; ");
    result.extend_from_slice(bytes(&cb(calls, "format", vec![&params])?)?);
    Ok(binary(result))
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    plain::register(group::register(query::register(module)))
        .function(wrap_function!(symfony_rust_header_utils_split))
        .function(wrap_function!(symfony_rust_header_utils_combine))
        .function(wrap_function!(symfony_rust_header_utils_render))
        .function(wrap_function!(symfony_rust_header_utils_quote))
        .function(wrap_function!(symfony_rust_header_utils_disposition))
}
