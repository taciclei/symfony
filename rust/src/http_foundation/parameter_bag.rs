use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, ZendLong, Zval};

use crate::registry::{array, copy, key, key_value, pending_exception};
pub(super) use crate::values::lookup_string as find_parameter;
use crate::values::{CheckedCall, call_closure};

mod hooks;

pub(super) use hooks::reset;

// A fresh promoted property takes a shallow array snapshot. PHP keeps the
// element references live and separates the array on the first write.
#[unsafe(no_mangle)]
extern "C" fn symfony_parameter_initialize(
    parameters: &Zval,
    field: &mut std::mem::MaybeUninit<Zval>,
) {
    field.write(parameters.shallow_clone());
}

#[php_function]
pub fn symfony_rust_parameter_all(
    name: &Zval,
    all: &Zval,
    read: &Zval,
    invalid: &Zval,
) -> PhpResult<Zval> {
    let whole_map = name.is_null();
    let reader = if whole_map { all } else { read };
    let value = match call_closure(reader, [])? {
        Some(value) => value,
        None => reader.try_call(vec![])?,
    };
    if !whole_map && !value.is_array() {
        if let Some(result) = call_closure(invalid, [copy(&value)])? {
            return Ok(result);
        }
        return Ok(invalid.try_call(vec![&value])?);
    }
    Ok(value)
}

#[php_function]
pub fn symfony_rust_parameter_get(name: &Zval, default: &Zval, read: &Zval) -> PhpResult<Zval> {
    let present = {
        let parameters = read.try_call(vec![])?;
        array(&parameters)?.get(key(name)?).is_some()
    };
    pending_exception()?;
    if !present {
        return Ok(copy(default));
    }
    let parameters = read.try_call(vec![])?;
    crate::subscriber::read(&parameters, copy(name), false)
}

#[unsafe(no_mangle)]
extern "C" fn symfony_parameter_value<'a>(
    parameters: &'a ZendHashTable,
    name: &Zval,
    default: &'a Zval,
) -> &'a Zval {
    find_parameter(parameters, name).unwrap_or_else(|| default.dereference())
}

// Borrow the complete map or a nested array, including immutable arrays.
// The caller owns an empty array for missing and null keys. A scalar needs
// the original PHP exception with the failing key and its runtime type.
#[unsafe(no_mangle)]
extern "C" fn symfony_parameter_array<'a>(
    parameters: &'a Zval,
    name: &Zval,
    empty: &'a Zval,
) -> Option<&'a Zval> {
    if name.is_null() {
        return Some(parameters);
    }
    match find_parameter(parameters.array()?, name) {
        Some(value) if value.is_array() => Some(value),
        Some(value) if !value.is_null() => None,
        _ => Some(empty),
    }
}

#[unsafe(no_mangle)]
extern "C" fn symfony_parameter_contains(parameters: &ZendHashTable, name: &Zval) -> bool {
    find_parameter(parameters, name).is_some()
}

#[php_function]
pub fn symfony_rust_parameter_has(name: &Zval, read: &Zval) -> PhpResult<bool> {
    let parameters = read.try_call(vec![])?;
    Ok(array(&parameters)?.get(key(name)?).is_some())
}

#[php_function]
pub fn symfony_rust_parameter_keys(read: &Zval) -> PhpResult<Zval> {
    let parameters = read.try_call(vec![])?;
    let mut keys = Zval::new_array();
    for (key, _) in array(&parameters)?.iter() {
        let key = key_value(key)?;
        let key = match key.long() {
            Some(index) => index.to_string().into_zval(false)?,
            None => key,
        };
        crate::listener_array(&mut keys)?.push(key)?;
    }
    Ok(keys)
}

#[php_function]
pub fn symfony_rust_parameter_string(
    bag: &Zval,
    name: &Zval,
    default: &Zval,
    invalid: &Zval,
) -> PhpResult<Zval> {
    let value = copy(&bag.call_method("get", vec![name, default])?);
    if !value.is_scalar()
        && !"is_a"
            .into_zval(false)?
            .try_call(vec![&value, &"Stringable"])?
            .coerce_to_bool()
    {
        return Ok(invalid.try_call(vec![])?);
    }
    Ok("strval".into_zval(false)?.try_call(vec![&value])?)
}

#[php_function]
pub fn symfony_rust_parameter_characters(
    bag: &Zval,
    name: &Zval,
    default: &Zval,
    pattern: &Zval,
) -> PhpResult<Zval> {
    let value = bag.call_method("getString", vec![name, default])?;
    Ok("preg_replace"
        .into_zval(false)?
        .try_call(vec![pattern, &"", &value])?)
}

// Restrict the direct conversion to native integers and plain decimal input.
// Zend retains whitespace, alternate spellings, failures and object coercion.
fn decimal(value: &Zval) -> Option<ZendLong> {
    if let Some(number) = value.long() {
        return Some(number);
    }
    let bytes = value.zend_str()?.as_bytes();
    if bytes.len() > 20 {
        return None;
    }
    let text = std::str::from_utf8(bytes).ok()?;
    let digits = text.strip_prefix(['+', '-']).unwrap_or(text);
    if digits.len() > 1 && digits.starts_with('0') {
        return None;
    }
    text.parse().ok()
}

#[unsafe(no_mangle)]
extern "C" fn symfony_bag_integer(
    parameters: &ZendHashTable,
    name: &Zval,
    default: &Zval,
    input: bool,
    result: &mut Zval,
) {
    if let Some(number) = decimal(find_parameter(parameters, name).unwrap_or(default))
        && super::filter::site(input, false).standard(true)
    {
        result.set_long(number);
    }
}

#[php_function]
pub fn symfony_rust_parameter_convert(
    bag: &Zval,
    name: &Zval,
    default: &Zval,
    filter: &Zval,
    options: &Zval,
    invalid: &Zval,
) -> PhpResult<Zval> {
    let value = copy(&bag.call_method("filter", vec![name, default, filter, options])?);
    if value.is_null() {
        return Ok(invalid.try_call(vec![])?);
    }
    Ok(value)
}

#[php_function]
pub fn symfony_rust_parameter_callback(
    bag: &Zval,
    name: &Zval,
    callback: &Zval,
    default: &Zval,
    flags: i64,
    filter: i64,
) -> PhpResult<Zval> {
    let mut options = Zval::new_array();
    crate::listener_array(&mut options)?.insert("options", copy(callback))?;
    if flags != 0 {
        crate::listener_array(&mut options)?.insert("flags", flags)?;
    }
    bag.call_method("filter", vec![name, default, &filter, &options])
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_parameter_all))
        .function(wrap_function!(symfony_rust_parameter_get))
        .function(wrap_function!(symfony_rust_parameter_has))
        .function(wrap_function!(symfony_rust_parameter_keys))
        .function(wrap_function!(symfony_rust_parameter_string))
        .function(wrap_function!(symfony_rust_parameter_characters))
        .function(wrap_function!(symfony_rust_parameter_convert))
        .function(wrap_function!(symfony_rust_parameter_callback))
}
