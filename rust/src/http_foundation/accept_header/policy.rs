use super::{Property, array, binary, bytes, cb, copy, key_value, pending_exception};
use crate::http_foundation::headers::builtin;
use crate::registry::get;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

#[php_function]
pub fn symfony_rust_accept_header_canonical(
    slots: &ZendHashTable,
    calls: &ZendHashTable,
) -> PhpResult<Zval> {
    for operation in ["params", "sort"] {
        cb(calls, operation, vec![])?;
        pending_exception()?;
    }
    let attributes = Property::at(slots, 0)?;
    let mut name = Property::at(slots, 1)?;
    let mut value = Property::at(slots, 2)?;
    let mut quoted = Property::at(slots, 3)?;
    let snapshot = copy(attributes.value());
    let mut parts = Vec::new();
    for (key, item) in array(&snapshot)?.iter() {
        value.set(copy(item))?;
        name.set(key_value(key)?)?;
        if value.value().dereference().is_null() {
            parts.push(bytes(&builtin("strval", vec![name.value()])?)?.to_vec());
            continue;
        }
        if value.value().dereference().zend_str().is_some()
            && cb(calls, "match", vec![])?.coerce_to_bool()
        {
            let mut escaped = vec![b'"'];
            escaped.extend_from_slice(bytes(&cb(calls, "escape", vec![])?)?);
            escaped.push(b'"');
            quoted.set(binary(escaped))?;
        } else {
            quoted.set(copy(value.value()))?;
        }
        parts.push(bytes(&cb(calls, "part", vec![])?)?.to_vec());
    }
    let mut output = bytes(&cb(calls, "value", vec![])?)?.to_vec();
    // Resolve implode only for a non-empty parameter list. A namespaced
    // implementation can also be installed while reading the item.
    if !parts.is_empty()
        && let Some(join) = calls.get("join")
    {
        let custom = join.try_call(vec![])?;
        if !custom.is_null() {
            let mut array = Zval::new_array();
            for part in parts {
                crate::listener_array(&mut array)?.push(binary(part))?;
            }
            output.extend_from_slice(bytes(&custom.try_call(vec![&array])?)?);
            return Ok(binary(output));
        }
    }
    for part in parts {
        output.push(b';');
        output.extend_from_slice(&part);
    }
    Ok(binary(output))
}

fn media(value: &[u8]) -> (&[u8], &[u8]) {
    match value.iter().position(|byte| *byte == b'/') {
        Some(index) => (&value[..index], &value[index + 1..]),
        None => (value, b"*"),
    }
}

#[php_function]
pub fn symfony_rust_accept_header_matches(calls: &ZendHashTable) -> PhpResult<bool> {
    let range = cb(calls, "range", vec![])?;
    let query = cb(calls, "query", vec![])?;
    let range = bytes(&range)?;
    let query = bytes(&query)?;
    if matches!(range, b"*" | b"*/*") {
        return Ok(cb(calls, "parameters", vec![])?.coerce_to_bool());
    }
    if query == b"*" {
        return Ok(false);
    }
    let query_media = query.contains(&b'/');
    let range_media = range.contains(&b'/');
    if query_media != range_media {
        return Ok(false);
    }
    if !query_media {
        return Ok(range == query && cb(calls, "parameters", vec![])?.coerce_to_bool());
    }
    let (query_type, query_subtype) = media(query);
    let (range_type, range_subtype) = media(range);
    if range_type != b"*" && range_type != query_type {
        return Ok(false);
    }
    if range_subtype != b"*" && range_subtype != query_subtype {
        return Ok(false);
    }
    Ok(cb(calls, "parameters", vec![])?.coerce_to_bool())
}

#[php_function]
pub fn symfony_rust_accept_header_parameters(
    slots: &ZendHashTable,
    calls: &ZendHashTable,
) -> PhpResult<bool> {
    for operation in ["query", "range"] {
        cb(calls, operation, vec![])?;
        pending_exception()?;
    }
    let query = Property::at(slots, 0)?;
    let range = Property::at(slots, 1)?;
    let mut name = Property::at(slots, 2)?;
    let mut range_value = Property::at(slots, 3)?;
    let mut query_value = Property::at(slots, 4)?;
    let snapshot = copy(range.value());
    for (key, item) in array(&snapshot)?.iter() {
        range_value.set(copy(item))?;
        name.set(key_value(key)?)?;
        let Some(value) = get(query.value(), name.value())? else {
            return Ok(false);
        };
        query_value.set(value)?;
        if range_value.value().dereference().is_null() {
            return Ok(query_value.value().dereference().is_null());
        }
        if query_value.value().dereference().is_null() {
            return Ok(false);
        }
        let query_lower = cb(calls, "query_lower", vec![])?;
        let range_lower = cb(calls, "range_lower", vec![])?;
        if bytes(&query_lower)? != bytes(&range_lower)? {
            return Ok(false);
        }
    }
    Ok(true)
}

#[php_function]
pub fn symfony_rust_accept_header_specificity(calls: &ZendHashTable) -> PhpResult<i64> {
    let range = cb(calls, "range", vec![])?;
    let query = cb(calls, "query", vec![])?;
    let count = cb(calls, "count", vec![])?
        .dereference()
        .long()
        .ok_or_else(|| PhpException::from("Expected a media parameter count."))?;
    let range = bytes(&range)?;
    let query = bytes(&query)?;
    if !query.contains(&b'/') && !range.contains(&b'/') {
        return Ok((if range != b"*" { 2000 } else { 1000 }) + count);
    }
    let (range_type, range_subtype) = media(range);
    Ok((if range_subtype != b"*" {
        3000
    } else if range_type != b"*" {
        2000
    } else {
        1000
    }) + count)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_accept_header_canonical))
        .function(wrap_function!(symfony_rust_accept_header_matches))
        .function(wrap_function!(symfony_rust_accept_header_parameters))
        .function(wrap_function!(symfony_rust_accept_header_specificity))
}
