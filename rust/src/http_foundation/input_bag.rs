use ext_php_rs::convert::IntoZval;
use ext_php_rs::exception::PhpResult;
use ext_php_rs::prelude::*;
use ext_php_rs::types::{ZendHashTable, Zval};

use crate::registry::{array, copy, key_value, pending_exception};
use crate::values::CheckedCall;

// Defer Stringable conversion, the bag sentinel and both diagnostics to
// the ordinary reader. An invalid default must win even on a hit.
#[unsafe(no_mangle)]
extern "C" fn symfony_input_scalar<'a>(
    parameters: &'a ZendHashTable,
    name: &Zval,
    default: &'a Zval,
) -> Option<&'a Zval> {
    let default = default.dereference();
    if !default.is_null() && !default.is_scalar() {
        return None;
    }
    let value = super::parameter_bag::find_parameter(parameters, name).unwrap_or(default);
    (value.is_null() || value.is_scalar()).then_some(value)
}

// Only plain writes can skip PHP's Stringable check and diagnostics.
// PHP still owns array separation, typed references and destructors.
#[unsafe(no_mangle)]
extern "C" fn symfony_input_plain(value: &Zval) -> bool {
    let value = value.dereference();
    value.is_null() || value.is_scalar() || value.is_array()
}

fn scalar_input(value: &Zval) -> PhpResult<bool> {
    Ok(value.is_null()
        || value.is_scalar()
        || "is_a"
            .into_zval(false)?
            .try_call(vec![value, &"Stringable"])?
            .coerce_to_bool())
}

#[php_function]
pub fn symfony_rust_input_get(
    bag: &Zval,
    default: &Zval,
    read: &Zval,
    invalid_default: &Zval,
    invalid_value: &Zval,
    method: &Zval,
) -> PhpResult<Zval> {
    let default = copy(default);
    if !scalar_input(&default)? {
        return Ok(invalid_default.try_call(vec![method])?);
    }
    let value = copy(&read.try_call(vec![])?);
    if value.is_identical(bag.dereference()) {
        return Ok(default);
    }
    if !scalar_input(&value)? {
        return Ok(invalid_value.try_call(vec![])?);
    }
    Ok(value)
}

#[php_function]
pub fn symfony_rust_input_set(
    value: &Zval,
    assign: &Zval,
    invalid: &Zval,
    method: &Zval,
) -> PhpResult {
    let value = copy(value);
    if !value.is_array() && !scalar_input(&value)? {
        invalid.try_call(vec![method])?;
        return Ok(());
    }
    assign.try_call(vec![])?;
    pending_exception()
}

#[php_function]
pub fn symfony_rust_input_add(bag: &Zval, inputs: &Zval) -> PhpResult {
    let inputs = copy(inputs);
    let mut item = Zval::null();
    for (name, value) in array(&inputs)?.iter() {
        // PHP keeps the current foreach value until the next assignment or function exit.
        drop(std::mem::replace(&mut item, copy(value)));
        pending_exception()?;
        let name = key_value(name)?;
        bag.call_method("set", vec![&name, &item])?;
    }
    drop(item);
    pending_exception()
}

#[php_function]
pub fn symfony_rust_input_replace(bag: &Zval, inputs: &Zval, clear: &Zval) -> PhpResult {
    clear.try_call(vec![])?;
    pending_exception()?;
    bag.call_method("add", vec![inputs])?;
    Ok(())
}

#[php_function]
pub fn symfony_rust_input_string(bag: &Zval, name: &Zval, default: &Zval) -> PhpResult<Zval> {
    let value = bag.call_method("get", vec![name, default])?;
    Ok("strval".into_zval(false)?.try_call(vec![&value])?)
}

pub fn register(module: ModuleBuilder) -> ModuleBuilder {
    module
        .function(wrap_function!(symfony_rust_input_get))
        .function(wrap_function!(symfony_rust_input_set))
        .function(wrap_function!(symfony_rust_input_add))
        .function(wrap_function!(symfony_rust_input_replace))
        .function(wrap_function!(symfony_rust_input_string))
}
