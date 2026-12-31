use ext_php_rs::convert::{IntoZval, IntoZvalDyn};
use ext_php_rs::exception::{PhpException, PhpResult};
use ext_php_rs::ffi::{IS_FALSE, IS_NULL, IS_STRING, IS_TRUE, IS_VOID, MAY_BE_ANY};
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use super::internal::dispatch;
use crate::registry::{array, copy, entry_reference, get, key_value, pending_exception};
use crate::subscriber::read;
use crate::values::{CheckedCall, assign_key, each};

mod date;
pub(super) mod initial;
mod lookup;
pub(super) mod render;
mod response;
mod targeted;

unsafe extern "C" {
    fn symfony_zend_array_key(value: *mut Zval, result: *mut Zval);
}

pub(super) fn builtin(name: &str, args: Vec<&dyn IntoZvalDyn>) -> PhpResult<Zval> {
    Ok(name.into_zval(false)?.try_call(args)?)
}

pub(super) fn cb(
    calls: &ZendHashTable,
    name: &str,
    args: Vec<&dyn IntoZvalDyn>,
) -> PhpResult<Zval> {
    let value = calls
        .get(name)
        .ok_or_else(|| PhpException::from("Missing header callback."))?;
    Ok(value.try_call(args)?)
}

pub(super) fn text(value: &str) -> PhpResult<Zval> {
    Ok(value.into_zval(false)?)
}

fn bytes(value: &Zval) -> PhpResult<&[u8]> {
    value
        .dereference()
        .zend_str()
        .map(|value| value.as_bytes())
        .ok_or_else(|| PhpException::from("Expected a header string."))
}

fn binary(value: Vec<u8>) -> Zval {
    let mut result = Zval::null();
    result.set_binary(value);
    result
}

fn normalize(value: &Zval) -> PhpResult<Zval> {
    Ok(binary(bytes(value)?.iter().map(normalize_byte).collect()))
}

fn normalize_byte(byte: &u8) -> u8 {
    if *byte == b'_' {
        b'-'
    } else {
        byte.to_ascii_lowercase()
    }
}

// Normalize the key before a single scalar replacement. PHP keeps the
// actual assignment so numeric offsets, references and destructors retain
// their normal Zend behavior. Cache-Control also needs the scoped parser.
fn write_key(key: &Zval) -> Zval {
    let normalized = key.zend_str().and_then(|name| {
        let bytes = name.as_bytes();
        let mut buffer = [0; 128];
        let key = buffer.get_mut(..bytes.len())?;
        for (out, byte) in key.iter_mut().zip(bytes) {
            *out = normalize_byte(byte);
        }
        if key == b"cache-control" {
            return None;
        }
        let mut name = Zval::null();
        name.set_zend_string(ext_php_rs::types::ZendStr::new(key, false));
        Some(name)
    });
    normalized.unwrap_or_else(Zval::null)
}

crate::frameless::frameless!(
    WRITE_KEY,
    c"symfony_rust_header_write_key",
    1 << IS_STRING | 1 << IS_NULL,
    write_key,
    key: c"key"
);

pub(super) fn register_direct(kind: u32) -> i32 {
    [
        WRITE_KEY.register_for(kind),
        ADD.register_for(kind),
        FIRST.register_for(kind),
        HAS.register_for(kind),
        CONTAINS.register_for(kind),
    ]
    .into_iter()
    .find(|result| *result != 0)
    .unwrap_or(0)
}

fn list(values: Vec<Zval>) -> PhpResult<Zval> {
    let mut result = Zval::new_array();
    for value in values {
        crate::listener_array(&mut result)?.push(value)?;
    }
    Ok(result)
}

pub(super) fn owned_reference(value: Zval) -> PhpResult<Zval> {
    let mut owner = list(vec![value])?;
    entry_reference(&mut owner, &0_i64.into_zval(false)?)
}

pub(super) fn put(values: &mut Zval, name: &Zval, value: &Zval) -> PhpResult {
    let mut name = copy(name);
    let mut key = Zval::null();
    // SAFETY: Owned zvals root the key during Zend's array-key conversion and diagnostics.
    unsafe { symfony_zend_array_key(&mut name, &mut key) };
    pending_exception()?;
    assign_key(values, &key, value)
}

fn at(values: &Zval, index: i64) -> PhpResult<Zval> {
    read(values, index.into_zval(false)?, false)
}

fn add(bag: &Zval, headers: &Zval) -> PhpResult<Zval> {
    let headers = copy(headers);
    let mut item = Zval::null();
    for (name, value) in array(&headers)?.iter() {
        drop(std::mem::replace(&mut item, copy(value)));
        pending_exception()?;
        dispatch(bag, "set", [&key_value(name)?, &item])?;
    }
    drop(item);
    pending_exception()?;
    Ok(Zval::null())
}

#[php_function]
pub fn symfony_rust_header_all(name: &Zval, all: &Zval, one: &Zval) -> PhpResult<Zval> {
    if name.is_null() {
        return Ok(all.try_call(vec![])?);
    }
    Ok(one.try_call(vec![&normalize(name)?])?)
}

#[php_function]
pub fn symfony_rust_header_keys(bag: &Zval) -> PhpResult<Zval> {
    let headers = bag.call_method("all", vec![])?;
    let mut result = Zval::new_array();
    for (name, _) in array(&headers)?.iter() {
        crate::listener_array(&mut result)?.push(builtin("strval", vec![&key_value(name)?])?)?;
    }
    Ok(result)
}

fn first(bag: &Zval, name: &Zval, default: &Zval) -> PhpResult<Zval> {
    let values = dispatch(bag, "all", [name])?;
    if array(&values)?.is_empty() {
        return Ok(copy(default));
    }
    if at(&values, 0)?.is_null() {
        return Ok(Zval::null());
    }
    at(&values, 0)
}

fn has(bag: &Zval, name: &Zval) -> PhpResult<Zval> {
    let name = normalize(name)?;
    let headers = dispatch(bag, "all", [])?;
    flag(get(&headers, &name)?.is_some())
}

fn flag(value: bool) -> PhpResult<Zval> {
    let mut result = Zval::null();
    result.set_bool(value);
    Ok(result)
}

fn contains(bag: &Zval, name: &Zval, needle: &Zval) -> PhpResult<Zval> {
    let values = dispatch(bag, "all", [name])?;
    flag(
        array(&values)?
            .iter()
            .any(|(_, value)| value.dereference().is_identical(needle)),
    )
}

crate::frameless::framed!(ADD, c"symfony_rust_header_add", 1 << IS_VOID, add, bag: c"bag", headers: c"headers");
crate::frameless::framed!(
    FIRST,
    c"symfony_rust_header_get",
    MAY_BE_ANY,
    first,
    bag: c"bag",
    name: c"name",
    default: c"default"
);
crate::frameless::framed!(
    HAS,
    c"symfony_rust_header_has",
    1 << IS_TRUE | 1 << IS_FALSE,
    has,
    bag: c"bag",
    name: c"name"
);
crate::frameless::framed!(
    CONTAINS,
    c"symfony_rust_header_contains",
    1 << IS_TRUE | 1 << IS_FALSE,
    contains,
    bag: c"bag",
    name: c"name",
    needle: c"needle"
);

#[php_function]
pub fn symfony_rust_header_set(
    name: &Zval,
    values: &Zval,
    replace: bool,
    calls: &ZendHashTable,
) -> PhpResult {
    let name = normalize(name)?;
    let values = copy(values);
    if values.is_array() {
        let values = builtin("array_values", vec![&values])?;
        if replace || !cb(calls, "isset", vec![&name])?.coerce_to_bool() {
            cb(calls, "put", vec![&name, &values])?;
        } else {
            let previous = cb(calls, "read", vec![&name])?;
            let merged = builtin("array_merge", vec![&previous, &values])?;
            cb(calls, "put", vec![&name, &merged])?;
        }
    } else if replace || !cb(calls, "isset", vec![&name])?.coerce_to_bool() {
        cb(calls, "put", vec![&name, &list(vec![values])?])?;
    } else {
        cb(calls, "append", vec![&name, &values])?;
    }
    if bytes(&name)? == b"cache-control" {
        let value = cb(calls, "read", vec![&name])?;
        let header = builtin("implode", vec![&", ", &value])?;
        let cache = cb(calls, "parse", vec![&header])?;
        cb(calls, "cache", vec![&cache])?;
    }
    pending_exception()
}

#[php_function]
pub fn symfony_rust_header_replace(bag: &Zval, headers: &Zval, calls: &ZendHashTable) -> PhpResult {
    cb(calls, "headers", vec![])?;
    cb(calls, "cache", vec![])?;
    bag.call_method("add", vec![headers])?;
    Ok(())
}

#[php_function]
pub fn symfony_rust_header_remove(name: &Zval, remove: &Zval, clear: &Zval) -> PhpResult {
    let name = normalize(name)?;
    remove.try_call(vec![&name])?;
    if bytes(&name)? == b"cache-control" {
        clear.try_call(vec![])?;
    }
    pending_exception()
}

#[php_function]
pub fn symfony_rust_header_cache_change(bag: &Zval, mutate: &Zval, format: &Zval) -> PhpResult {
    mutate.try_call(vec![])?;
    let header = format.try_call(vec![])?;
    bag.call_method("set", vec![&"Cache-Control", &header])?;
    Ok(())
}

#[php_function]
pub fn symfony_rust_header_cache_string(sort: &Zval, read: &Zval) -> PhpResult<Zval> {
    sort.try_call(vec![])?;
    let directives = read.try_call(vec![])?;
    builtin(
        "Symfony\\Component\\HttpFoundation\\HeaderUtils::toString",
        vec![&directives, &","],
    )
}

#[php_function]
pub fn symfony_rust_header_cache_parse(header: &Zval) -> PhpResult<Zval> {
    if builtin(
        "preg_match",
        vec![&r#"/[^\x20-\x7E]|["\\]|=[^,=]*+=/"#, header],
    )?
    .coerce_to_bool()
    {
        let parts = builtin(
            "Symfony\\Component\\HttpFoundation\\HeaderUtils::split",
            vec![header, &",="],
        )?;
        return builtin(
            "Symfony\\Component\\HttpFoundation\\HeaderUtils::combine",
            vec![&parts],
        );
    }
    let mut result = Zval::new_array();
    for directive in bytes(header)?.split(|byte| *byte == b',') {
        let mut parts = directive.splitn(2, |byte| *byte == b'=');
        let name = parts
            .next()
            .unwrap_or_default()
            .trim_ascii()
            .iter()
            .map(u8::to_ascii_lowercase)
            .collect::<Vec<_>>();
        let value = match parts.next() {
            Some(value) => binary(value.trim_ascii().to_vec()),
            None if name.is_empty() => continue,
            None => true.into_zval(false)?,
        };
        put(&mut result, &binary(name), &value)?;
    }
    Ok(result)
}

#[php_function]
pub fn symfony_rust_header_string(bag: &Zval, iterate: &Zval) -> PhpResult<Zval> {
    let headers = bag.call_method("all", vec![])?;
    if array(&headers)?.is_empty() {
        return text("");
    }
    let headers = owned_reference(copy(&headers))?;
    builtin("ksort", vec![&headers])?;
    let mut width = 0;
    for (name, _) in array(&headers)?.iter() {
        width = width.max(bytes(&builtin("strval", vec![&key_value(name)?])?)?.len());
    }
    let format = format!("%-{}s %s\r\n", width + 1);
    let mut content = Vec::new();
    for (name, values) in array(&headers)?.iter() {
        let name = builtin("ucwords", vec![&key_value(name)?, &"-"])?;
        let mut label = bytes(&name)?.to_vec();
        label.push(b':');
        let label = binary(label);
        let values = copy(values);
        each(&values, iterate, |_, value| {
            let line = builtin("sprintf", vec![&format, &label, &value])?;
            content.extend_from_slice(bytes(&line)?);
            Ok(())
        })?;
    }
    Ok(binary(content))
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    let module = initial::register(targeted::register(module))
        .function(wrap_function!(symfony_rust_header_all))
        .function(wrap_function!(symfony_rust_header_keys))
        .function(wrap_function!(symfony_rust_header_set))
        .function(wrap_function!(symfony_rust_header_replace))
        .function(wrap_function!(symfony_rust_header_remove))
        .function(wrap_function!(symfony_rust_header_cache_change))
        .function(wrap_function!(symfony_rust_header_cache_string))
        .function(wrap_function!(symfony_rust_header_cache_parse))
        .function(wrap_function!(symfony_rust_header_string));
    response::register(date::register(module))
}
