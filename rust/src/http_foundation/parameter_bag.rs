use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use crate::registry::{array, copy, key, key_value, pending_exception};
use crate::values::CheckedCall;

#[php_function]
pub fn symfony_rust_parameter_all(
    name: &Zval,
    all: &Zval,
    read: &Zval,
    invalid: &Zval,
) -> PhpResult<Zval> {
    if name.is_null() {
        return Ok(all.try_call(vec![])?);
    }
    let value = read.try_call(vec![])?;
    if !value.is_array() {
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

// The exact bag reader supplies a typed string without calling userland.
#[unsafe(no_mangle)]
extern "C" fn symfony_parameter_contains(parameters: &ZendHashTable, name: &Zval) -> bool {
    name.dereference()
        .zend_str()
        .is_some_and(|key| parameters.get(key).is_some())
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
