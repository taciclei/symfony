use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ArrayKey, ZendHashTable, Zval};

use super::super::super::headers::{builtin, cb};
use super::super::super::internal::call_closure;
use super::super::bytes;
use super::walk;
use crate::registry::{array, copy, key_value, pending_exception};
use crate::subscriber::read;
use crate::values::{CheckedCall, Property, builtin_function, visit};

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

// A row containing a placeholder can be split even when the placeholder
// follows an escaped quote. Invalid UTF-8 can also turn into a placeholder
// under JSON_INVALID_UTF8_IGNORE. Leave both to the original walk.
fn plain_string(bytes: &[u8], marker: &[u8]) -> bool {
    // A quote inside a JSON string is escaped. Only the closing quote
    // can immediately follow a literal marker in the encoded text.
    !bytes.ends_with(marker) && simdutf8::basic::from_utf8(bytes).is_ok()
}

fn scalar(value: &Zval) -> bool {
    value.is_null()
        || value.is_bool()
        || value.is_long()
        || value.double().is_some_and(f64::is_finite)
}

fn plain_array(values: &ZendHashTable, marker: &[u8], depth: usize) -> bool {
    depth != 0
        && visit(values, |entry| {
            if entry
                .key
                .is_some_and(|key| !plain_string(key.as_bytes(), marker))
            {
                return false;
            }
            let value = entry.value;
            if value.is_reference() {
                return false;
            }
            if let Some(text) = value.zend_str() {
                return plain_string(text.as_bytes(), marker);
            }
            if let Some(nested) = value.array() {
                return plain_array(nested, marker, depth - 1);
            }
            scalar(value)
        })
}

fn direct_row(value: &Zval, calls: &ZendHashTable) -> bool {
    let value = value.dereference();
    let Some(values) = value.array() else {
        // Scalars and stdClass never iterate. Preserve the namespace
        // hooks that run before a value is encoded.
        return (scalar(value)
            || value.is_string()
            || value
                .object()
                .and_then(|object| object.get_class_entry().name())
                == Some("stdClass"))
            && builtin_function(
                r"symfony\component\httpfoundation\is_iterable",
                "is_iterable",
            )
            && builtin_function(
                r"symfony\component\httpfoundation\json_encode",
                "json_encode",
            );
    };
    let Some(marker) = calls.get("placeholder").and_then(Zval::zend_str) else {
        // Callback tables from the previous PHP adapter have no marker.
        return false;
    };
    // No PHP calls while array slots are borrowed. Bound recursion even
    // for shared, deeply nested inputs. PHP still handles unusual layouts.
    plain_array(values, marker.as_bytes(), 16) && ordinary_array_functions()
}

fn ordinary_array_functions() -> bool {
    builtin_function(
        r"symfony\component\httpfoundation\array_walk_recursive",
        "array_walk_recursive",
    ) && builtin_function(
        r"symfony\component\httpfoundation\json_encode",
        "json_encode",
    )
}

#[php_function]
pub fn symfony_rust_http_stream_json_data(data: &Zval, calls: &ZendHashTable) -> PhpResult {
    let operation = if data.dereference().is_array() {
        if direct_row(data, calls) {
            "encode"
        } else {
            "array"
        }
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

// Collect ordinary object leaves in traversal order. Copy only the paths
// that need a marker, leaving the caller's array and its keys unchanged.
// A reference can publish an assignment (or throw) during the PHP walk.
// In that case discard this private copy and let PHP perform the whole walk.
fn project(data: &Zval, marker: &Zval, objects: &mut ZendHashTable, depth: usize) -> Option<Zval> {
    let depth = depth.checked_sub(1)?;
    let token = marker.zend_str()?.as_bytes();
    let mut body = copy(data);
    let complete = visit(data.array()?, |entry| {
        let value = entry.value;
        if value.is_reference()
            || entry.key.is_some_and(|key| key.as_bytes() == token)
            || value
                .zend_str()
                .is_some_and(|text| text.as_bytes() == token)
        {
            return false;
        }
        let replacement = if value.is_object() {
            if objects.push(copy(value)).is_err() {
                return false;
            }
            copy(marker)
        } else if value.is_array() {
            let before = objects.len();
            let Some(child) = project(value, marker, objects, depth) else {
                return false;
            };
            if before == objects.len() {
                return true;
            }
            child
        } else {
            return true;
        };
        let key = entry
            .key
            .map_or(ArrayKey::Long(entry.index as i64), ArrayKey::ZendString);
        let Some(slot) = crate::listener_array(&mut body)
            .ok()
            .and_then(|array| array.get_mut(key))
        else {
            return false;
        };
        // The original input roots every displaced value until the scan ends.
        *slot = replacement;
        true
    });
    complete.then_some(body)
}

#[php_function]
#[php(sensitive(data))]
pub fn symfony_rust_http_stream_json_prepare(data: &Zval, marker: &Zval) -> Option<Zval> {
    if !ordinary_array_functions() {
        return None;
    }
    let mut objects = Zval::new_array();
    let body = project(data, marker, crate::listener_array(&mut objects).ok()?, 16)?;
    let mut result = Zval::new_array();
    let pair = crate::listener_array(&mut result).ok()?;
    pair.push(body).ok()?;
    pair.push(objects).ok()?;
    Some(result)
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
    while let Some(index) = memchr::memmem::find(rest, &delimiter) {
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
        emit(calls, &part)?;
        send_value(calls, current.value())?;
    }
    drop(generators);
    pending_exception()?;
    let last = (array(&pieces)?.len() as i64 - 1).into_zval(false)?;
    emit(calls, &read(&pieces, last, false)?)
}

// Keep arguments on the stack for the closures supplied by Symfony.
// Older callback tables and arbitrary PHP callables still work.
fn emit(calls: &ZendHashTable, part: &Zval) -> PhpResult {
    if let Some(output) = calls.get("emit")
        && call_closure(output, [copy(part)])?.is_some()
    {
        return pending_exception();
    }
    cb(calls, "emit", vec![part])?;
    pending_exception()
}

fn invoke(calls: &ZendHashTable, name: &str) -> PhpResult {
    if let Some(callback) = calls.get(name)
        && call_closure(callback, [])?.is_some()
    {
        return pending_exception();
    }
    cb(calls, name, vec![])?;
    pending_exception()
}

// Output and key conversion can re-enter PHP. Inspect the live item
// after those callbacks and before advancing the iterator.
fn send_value(calls: &ZendHashTable, value: &Zval) -> PhpResult {
    let operation = if calls.get("row").is_some() && direct_row(value, calls) {
        "row"
    } else if value.array().is_some() && calls.get("array").is_some() {
        // We already checked the row. Avoid a second pass via streamData.
        "array"
    } else {
        "stream"
    };
    invoke(calls, operation)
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
    let comma = ",".into_zval(false)?;
    walk::each(iterable, &mut item, Some(&mut key), |item, key| {
        if first {
            first = false;
            map = key
                .ok_or_else(|| PhpException::from("Missing stream key."))?
                .value()
                .dereference()
                .long()
                != Some(0);
            emit(calls, &if map { "{" } else { "[" }.into_zval(false)?)?;
        } else {
            emit(calls, &comma)?;
        }
        if map {
            invoke(calls, "key")?;
        }
        send_value(calls, item.value())
    })?;
    if first {
        emit(calls, &"[".into_zval(false)?)?;
    }
    emit(calls, &if map { "}" } else { "]" }.into_zval(false)?)
}

pub(super) fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_http_stream_json_type))
        .function(wrap_function!(symfony_rust_http_stream_json_start))
        .function(wrap_function!(symfony_rust_http_stream_json_data))
        .function(wrap_function!(symfony_rust_http_stream_json_prepare))
        .function(wrap_function!(symfony_rust_http_stream_json_leaf))
        .function(wrap_function!(symfony_rust_http_stream_json_array))
        .function(wrap_function!(symfony_rust_http_stream_json_iterable))
}
